<?php

namespace App\Services\Intune;

use App\IntuneCompliance;
use App\Models\Asset;
use App\Models\DeviceType;
use App\Models\IntuneDevice;
use App\Models\SsoIdentity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packstub\Flow\Facades\Flow;

class Inventory
{
    private const array FIELDS = ['azureADDeviceId', 'deviceName', 'serialNumber', 'manufacturer', 'model', 'operatingSystem', 'osVersion', 'complianceState', 'managementAgent', 'lastSyncDateTime', 'userId', 'userPrincipalName', 'userDisplayName', 'wiFiMacAddress', 'isEncrypted', 'totalStorageSpaceInBytes', 'freeStorageSpaceInBytes'];

    private const string TAG_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private GraphClient $graph) {}

    /** @return array{devices:int, linked:int, unmatched:int, created:int, updated:int} */
    public function sync(): array
    {
        return Cache::lock('intune:inventory', 1800)->block(1, function (): array {
            $tenant = $this->graph->tenantId();
            $remote = collect($this->graph->devices())->unique(fn (array $row): string => strtolower($row['id']))->values();
            $serialCounts = $remote->countBy(fn (array $row): string => self::serial($row['serialNumber'] ?? null));
            $assets = Asset::query()->whereNotNull('serial_number')->get(['id', 'serial_number'])->groupBy(fn (Asset $asset): string => self::serial($asset->serial_number));
            $created = 0;
            $updated = 0;
            foreach ($remote as $row) {
                $changes = Flow::suppress(fn (): array => DB::transaction(function () use ($tenant, $row, $serialCounts, $assets): array {
                    $device = IntuneDevice::where('tenant_id', $tenant)->where('managed_device_id', strtolower($row['id']))->lockForUpdate()->first() ?? new IntuneDevice;
                    $serial = self::serial($row['serialNumber'] ?? null);
                    if ($device->asset_id === null && $serial !== '' && $serialCounts[$serial] === 1 && ($assets[$serial] ?? collect())->count() === 1) {
                        $asset = $assets[$serial]->first();
                        Asset::whereKey($asset->id)->lockForUpdate()->firstOrFail();
                        if (! IntuneDevice::where('asset_id', $asset->id)->exists()) {
                            $device->asset_id = $asset->id;
                        }
                    }
                    $isNewAsset = $device->asset_id === null;
                    $assetUpdated = false;
                    if ($isNewAsset) {
                        $asset = $this->importAsset($row);
                        $device->asset_id = $asset->id;
                        activity('intune')->performedOn($asset)->event('imported')->withProperties([
                            'tenant_id' => $tenant, 'managed_device_id' => strtolower($row['id']),
                        ])->log('Device imported from Microsoft Intune');
                        $managedValues = $this->assetValues($row, $row['id']);
                    } else {
                        $asset = Asset::whereKey($device->asset_id)->lockForUpdate()->firstOrFail();
                        $previousValues = $device->managed_asset_values;
                        if ($previousValues === null && $asset->creation_source === 'intune') {
                            $previousValues = $this->assetValues($device->data ?? [], $device->managed_device_id);
                        }
                        $managedValues = array_filter($previousValues ?? [], fn (mixed $previous, string $field): bool => $asset->getAttribute($field) === $previous, ARRAY_FILTER_USE_BOTH);
                        $assignmentOverridden = collect(['assigned_user_id', 'assigned_to'])->contains(fn (string $field): bool => array_key_exists($field, $previousValues ?? [])
                                ? $asset->getAttribute($field) !== $previousValues[$field]
                                : filled($asset->getAttribute($field)));
                        if ($assignmentOverridden) {
                            // Keep assignment overrides recognizable even if Graph omits the user fields in a later response.
                            $managedValues = [...$managedValues, ...Arr::only($previousValues ?? [], ['assigned_user_id', 'assigned_to'])];
                        }
                        foreach ($this->assetValues($row, $row['id'], false) as $field => $value) {
                            if (in_array($field, ['assigned_to', 'assigned_user_id'], true) && $assignmentOverridden) {
                                continue;
                            }
                            $current = $asset->getAttribute($field);
                            if ($field === 'name' && $value === null) {
                                continue;
                            }
                            if (blank($current) || (array_key_exists($field, $previousValues ?? []) && $current === $previousValues[$field])) {
                                $asset->setAttribute($field, $value);
                                $managedValues[$field] = $value;
                            }
                        }
                        $assetUpdated = $asset->isDirty();
                        if ($assetUpdated) {
                            $asset->save();
                        }
                        if (($managedValues['assigned_user_id'] ?? null) !== null && $asset->assigned_user_id === $managedValues['assigned_user_id']) {
                            $managedValues['assigned_to'] = $asset->assigned_to;
                        }
                    }
                    $snapshot = Arr::only($row, self::FIELDS);
                    $deviceUpdated = ! $isNewAsset && ($assetUpdated || $device->data != $snapshot || ! $device->is_present);
                    $device->forceFill(['managed_asset_values' => $managedValues, 'tenant_id' => $tenant, 'managed_device_id' => strtolower($row['id']), 'data' => $snapshot, 'synced_at' => now(), 'is_present' => true])->save();

                    return ['created' => $isNewAsset ? 1 : 0, 'updated' => $deviceUpdated ? 1 : 0];
                }, 3));
                $created += $changes['created'];
                $updated += $changes['updated'];
            }
            $result = DB::transaction(function () use ($tenant, $remote, $created, $updated): array {
                IntuneDevice::where('tenant_id', $tenant)->whereNotIn('managed_device_id', $remote->map(fn (array $row): string => strtolower($row['id'])))->update(['is_present' => false]);
                $linked = IntuneDevice::where('tenant_id', $tenant)->where('is_present', true)->whereNotNull('asset_id')->count();

                return ['devices' => $remote->count(), 'linked' => $linked, 'unmatched' => $remote->count() - $linked, 'created' => $created, 'updated' => $updated];
            });
            $this->updateSyncStatuses($tenant);
            Cache::forever('intune:sync:'.$tenant, [...$result, 'at' => now()->toIso8601String()]);

            return $result;
        });
    }

    /**
     * Devices in use whose last check-in with Intune is more than IntuneCompliance::STALE_DAYS days ago become "Out of sync",
     * and return to "In use" after their next check-in. This includes devices Intune no longer reports. The other statuses
     * (in stock, in repair, retired) are set by hand and are left alone.
     */
    private function updateSyncStatuses(string $tenant): void
    {
        $cutoff = now()->subDays(IntuneCompliance::STALE_DAYS);
        Asset::query()->whereIn('status', ['in_use', 'out_of_sync'])
            ->whereHas('intuneDevice', fn (Builder $query): Builder => $query->where('tenant_id', $tenant))
            ->with('intuneDevice')->lazyById(200)
            ->each(function (Asset $asset) use ($cutoff): void {
                $lastSeen = $asset->lastSeenAt();
                $status = $lastSeen === null ? null : ($lastSeen->lt($cutoff) ? 'out_of_sync' : 'in_use');
                if ($status === null || $status === $asset->status) {
                    return;
                }
                Flow::suppress(fn () => DB::transaction(function () use ($asset, $status): void {
                    $current = Asset::whereKey($asset->id)->lockForUpdate()->first();
                    if ($current !== null && in_array($current->status, ['in_use', 'out_of_sync'], true)) {
                        $current->update(['status' => $status]);
                    }
                }));
            });
    }

    /** @param array<string, mixed> $row */
    private function importAsset(array $row): Asset
    {
        $asset = new Asset([
            ...$this->assetValues($row, $row['id']),
            'asset_tag' => self::assetTag($row['serialNumber'] ?? null),
            'category' => $this->category($row['operatingSystem'] ?? null), 'status' => 'in_use',
        ]);
        $asset->forceFill(['creation_source' => 'intune'])->save();

        return $asset;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string|int|null>
     */
    private function assetValues(array $row, string $deviceId, bool $fillMissing = true): array
    {
        $values = [];
        $name = self::text($row['deviceName'] ?? null);
        if ($fillMissing || array_key_exists('deviceName', $row)) {
            $values['name'] = $fillMissing ? ($name ?? self::text($row['model'] ?? null) ?? __('Intune device :id', ['id' => substr($deviceId, 0, 8)])) : $name;
            $values['network_name'] = $name;
        }
        foreach (['manufacturer' => 'manufacturer', 'model' => 'model', 'serial_number' => 'serialNumber'] as $field => $remoteField) {
            if ($fillMissing || array_key_exists($remoteField, $row)) {
                $values[$field] = $field === 'serial_number' && self::serial($row[$remoteField] ?? null) === '' ? null : self::text($row[$remoteField] ?? null);
            }
        }
        if ($fillMissing || array_key_exists('userId', $row) || array_key_exists('userDisplayName', $row) || array_key_exists('userPrincipalName', $row)) {
            $user = $this->matchedUser($row);
            $values['assigned_user_id'] = $user?->id;
            $values['assigned_to'] = $user?->name ?? self::text($row['userDisplayName'] ?? null) ?? self::text($row['userPrincipalName'] ?? null);
        }
        if ($fillMissing || array_key_exists('wiFiMacAddress', $row)) {
            $mac = is_string($row['wiFiMacAddress'] ?? null) ? trim($row['wiFiMacAddress']) : '';
            $mac = preg_match('/^(?:[a-fA-F0-9]{12}|(?:[a-fA-F0-9]{2}[:-]){5}[a-fA-F0-9]{2})$/D', $mac) === 1
                ? strtoupper(str_replace([':', '-'], '', $mac)) : '';
            $values['mac_address_wlan'] = strlen($mac) === 12 && $mac !== '000000000000' ? implode(':', str_split($mac, 2)) : null;
        }

        return $values;
    }

    /** @param array<string, mixed> $row */
    private function matchedUser(array $row): ?User
    {
        $issuer = 'https://login.microsoftonline.com/'.$this->graph->tenantId().'/v2.0';
        $externalId = $row['userId'] ?? null;
        if (is_string($externalId) && Str::isUuid($externalId)) {
            $identity = SsoIdentity::where('provider', 'microsoft')->where('issuer', $issuer)->whereRaw('LOWER(provider_id) = ?', [strtolower($externalId)])->first();
            if ($identity !== null) {
                return $identity->user;
            }
        }
        $email = self::text($row['userPrincipalName'] ?? null);
        if ($email === null || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $matches = User::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->limit(2)->get();
        if ($matches->count() !== 1) {
            return null;
        }
        $user = $matches->first();
        $identities = $user->ssoIdentities()->where('provider', 'microsoft')->get();
        if ($identities->isNotEmpty() && ! $identities->contains(fn (SsoIdentity $identity): bool => $identity->issuer === $issuer
            && (! is_string($externalId) || ! Str::isUuid($externalId) || strtolower($identity->provider_id) === strtolower($externalId)))) {
            return null;
        }

        return $user;
    }

    private function category(mixed $operatingSystem): string
    {
        $preferred = match (is_string($operatingSystem) ? strtolower(trim($operatingSystem)) : '') {
            'windows', 'macos', 'mac os x', 'os x', 'linux' => 'client',
            'android', 'android enterprise', 'androidforwork', 'ios', 'ipados', 'windows phone' => 'phone',
            default => 'other',
        };
        $code = DeviceType::defaultCode($preferred);
        if ($code !== null) {
            return $code;
        }
        $type = DeviceType::where('name', __(DeviceType::DEFAULTS['other']))->first();
        if ($type === null) {
            $type = new DeviceType(['name' => __(DeviceType::DEFAULTS['other'])]);
            $type->forceFill(['code' => 'other'])->save();
        }

        return $type->code;
    }

    /**
     * Asset tag for a device imported from Intune: INT- and 8 characters of a hash of the serial number, salted with the
     * installation's app key, so every tag has the same length and the serial number cannot be read back or guessed. The
     * characters leave out look-alikes (0/O, 1/I/L). Without a usable serial number, or when the tag is already taken, the
     * 8 characters are random.
     */
    public static function assetTag(mixed $serial, ?int $ignoreAssetId = null): string
    {
        $taken = fn (string $tag): bool => Asset::query()->where('asset_tag', $tag)->when($ignoreAssetId !== null, fn ($query) => $query->whereKeyNot($ignoreAssetId))->exists();
        $serial = self::serial($serial);
        if ($serial !== '') {
            $tag = self::tagCode(hash_hmac('sha256', $serial, 'infravo-asset-tag|'.config('app.key'), true));
            if (! $taken($tag)) {
                return $tag;
            }
        }
        do {
            $tag = self::tagCode(random_bytes(8));
        } while ($taken($tag));

        return $tag;
    }

    private static function tagCode(string $bytes): string
    {
        $code = '';
        for ($index = 0; $index < 8; $index++) {
            $code .= self::TAG_ALPHABET[ord($bytes[$index]) % strlen(self::TAG_ALPHABET)];
        }

        return 'INT-'.$code;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '') : '';

        return $text === '' ? null : mb_substr($text, 0, 255);
    }

    private static function serial(mixed $value): string
    {
        $serial = is_string($value) ? mb_strtoupper(trim($value)) : '';

        return in_array($serial, ['', 'UNKNOWN', 'DEFAULT STRING', 'SYSTEM SERIAL NUMBER', 'TO BE FILLED BY O.E.M.', 'NONE', 'N/A'], true) || preg_match('/^[0F\s-]+$/', $serial) === 1 ? '' : $serial;
    }
}
