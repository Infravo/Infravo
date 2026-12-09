<?php

namespace App\Services\Software;

use App\ApplicationSettings;
use App\Models\IntuneDevice;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use App\Services\Intune\GraphClient;
use App\Services\Intune\GraphRequestFailed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Packstub\Flow\Facades\Flow;

class SoftwareInventory
{
    public const int BATCH_SIZE = 25;

    public const int STALE_AFTER_HOURS = 6;

    public function __construct(private GraphClient $graph, private SoftwareNoiseFilter $filter) {}

    /**
     * Reads the apps of the next devices that are due. A device Graph no longer knows (404) is skipped; any other error ends
     * the run, since it hits every device alike (permissions, sign-in, throttling). Records the run, and the last error with
     * its HTTP status, for the status under Settings.
     *
     * @return array{devices:int, failed:int, changed:int}
     */
    public function sync(int $limit = self::BATCH_SIZE): array
    {
        return Cache::lock('intune:software', 600)->block(1, function () use ($limit): array {
            try {
                $tenant = $this->graph->tenantId();
            } catch (ValidationException $exception) {
                $this->record(null, ['devices' => 0, 'failed' => 0, 'changed' => 0], $exception);
                throw $exception;
            }
            $this->removeInstallationsOfMissingDevices($tenant);
            $devices = $this->due($tenant)->orderByRaw('software_synced_at IS NOT NULL')->orderBy('software_synced_at')->limit($limit)->get();
            $read = 0;
            $failed = 0;
            $changed = 0;
            $error = null;
            $products = [];
            foreach ($devices as $device) {
                try {
                    $apps = $this->graph->detectedApps($device->managed_device_id);
                } catch (ValidationException $exception) {
                    $failed++;
                    $error = $exception;
                    if ($exception instanceof GraphRequestFailed && $exception->httpStatus === 404) {
                        continue;
                    }

                    break;
                }
                $changed += $this->syncDevice($device, [...$this->operatingSystem($device), ...$this->applications($apps)], $products);
                $read++;
            }
            $result = ['devices' => $read, 'failed' => $failed, 'changed' => $changed];
            $this->record($tenant, $result, $error);

            return $result;
        });
    }

    /** Makes every present device due now instead of after STALE_AFTER_HOURS. */
    public static function requestFullSync(string $tenant): void
    {
        Cache::put('intune:software-requested:'.$tenant, now()->toIso8601String(), now()->addHours(self::STALE_AFTER_HOURS));
    }

    /** @return array{total:int, waiting:int} */
    public function progress(string $tenant): array
    {
        return ['total' => IntuneDevice::where('tenant_id', $tenant)->where('is_present', true)->count(), 'waiting' => $this->due($tenant)->count()];
    }

    /** @return array{at:string, devices:int, failed:int, changed:int, error:?array{status:?int, message:string, detail?:?string, at:string}}|null */
    public static function status(string $tenant): ?array
    {
        return Cache::get('intune:software:'.$tenant);
    }

    private function due(string $tenant): Builder
    {
        $cutoff = now()->subHours(self::STALE_AFTER_HOURS);
        $requested = Cache::get('intune:software-requested:'.$tenant);
        if (is_string($requested) && Carbon::parse($requested)->isAfter($cutoff)) {
            $cutoff = Carbon::parse($requested);
        }

        return IntuneDevice::where('tenant_id', $tenant)->where('is_present', true)
            ->where(fn ($query) => $query->whereNull('software_synced_at')->orWhere('software_synced_at', '<', $cutoff));
    }

    /** @param  array{devices:int, failed:int, changed:int}  $result */
    private function record(?string $tenant, array $result, ?ValidationException $error): void
    {
        $tenant ??= strtolower((string) (app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? ''));
        if ($tenant === '') {
            return;
        }
        $previous = self::status($tenant);
        Cache::forever('intune:software:'.$tenant, [...$result, 'at' => now()->toIso8601String(),
            'error' => $error === null ? ($result['devices'] > 0 ? null : ($previous['error'] ?? null)) : [
                'status' => $error instanceof GraphRequestFailed ? $error->httpStatus : null,
                'message' => (string) collect($error->errors())->flatten()->first(),
                'detail' => $error instanceof GraphRequestFailed ? $error->graphError : null, 'at' => now()->toIso8601String(),
            ]]);
    }

    /**
     * @param  list<array{name:string, vendor:?string, version:string}>  $entries
     * @param  array<string, SoftwareProduct>  $products
     */
    public function syncDevice(IntuneDevice $device, array $entries, array &$products = []): int
    {
        return Flow::suppress(fn (): int => DB::transaction(function () use ($device, $entries, &$products): int {
            $changed = 0;
            $existing = $device->softwareInstallations()->get()->keyBy(fn (SoftwareInstallation $installation): string => $installation->software_product_id.'|'.$installation->version);
            $seen = [];
            foreach ($entries as $entry) {
                $product = $products[SoftwareProduct::keyFor($entry['name'])] ??= $this->product($entry['name'], $entry['vendor']);
                $key = $product->id.'|'.$entry['version'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $installation = $existing[$key] ?? null;
                if ($installation === null) {
                    $installation = new SoftwareInstallation;
                    $installation->forceFill(['software_product_id' => $product->id, 'intune_device_id' => $device->id, 'version' => $entry['version'], 'source' => 'intune']);
                    $changed++;
                }
                $installation->forceFill(['last_seen_at' => now()])->save();
            }
            $stale = $existing->reject(fn (SoftwareInstallation $installation, string $key): bool => isset($seen[$key]));
            if ($stale->isNotEmpty()) {
                SoftwareInstallation::whereKey($stale->pluck('id'))->delete();
                $changed += $stale->count();
            }
            $device->forceFill(['software_synced_at' => now()])->save();

            return $changed;
        }, 3));
    }

    /**
     * @param  list<array<string, mixed>>  $apps
     * @return list<array{name:string, vendor:?string, version:string}>
     */
    private function applications(array $apps): array
    {
        $entries = [];
        foreach ($apps as $app) {
            $name = self::text($app['displayName'] ?? null, 255);
            if ($name === null || $this->filter->isNoise($name)) {
                continue;
            }
            $entries[] = ['name' => $name, 'vendor' => self::text(SoftwarePublisher::name(self::text($app['publisher'] ?? null, 2000)), 255), 'version' => self::text($app['version'] ?? null, 120) ?? ''];
        }

        return $entries;
    }

    /** @return list<array{name:string, vendor:?string, version:string}> */
    private function operatingSystem(IntuneDevice $device): array
    {
        $system = strtolower(trim((string) ($device->data['operatingSystem'] ?? '')));
        $version = self::text($device->data['osVersion'] ?? null, 120) ?? '';
        $build = (int) (explode('.', $version)[2] ?? 0);
        $entry = match (true) {
            $system === 'windows' && $build >= 22000 => ['Windows 11', 'Microsoft'],
            $system === 'windows' => ['Windows 10', 'Microsoft'],
            in_array($system, ['macos', 'mac os x', 'os x'], true) => ['macOS', 'Apple'],
            $system === 'ios' => ['iOS', 'Apple'],
            $system === 'ipados' => ['iPadOS', 'Apple'],
            str_starts_with($system, 'android') => ['Android', 'Google'],
            $system === 'linux' => ['Linux', null],
            default => null,
        };

        return $entry === null ? [] : [['name' => $entry[0], 'vendor' => $entry[1], 'version' => $version]];
    }

    private function product(string $name, ?string $vendor): SoftwareProduct
    {
        $product = SoftwareProduct::where('name_key', SoftwareProduct::keyFor($name))->first();
        if ($product === null) {
            $product = new SoftwareProduct(['name' => $name, 'vendor' => $vendor]);
            $product->forceFill(['source' => 'intune'])->disableLogging()->save();
        } elseif ($product->vendor === null && $vendor !== null) {
            $product->vendor = $vendor;
            $product->disableLogging()->save();
        }

        return $product;
    }

    private function removeInstallationsOfMissingDevices(string $tenant): void
    {
        SoftwareInstallation::where('source', 'intune')
            ->whereIn('intune_device_id', IntuneDevice::where('tenant_id', $tenant)->where('is_present', false)->select('id'))->delete();
    }

    private static function text(mixed $value, int $length): ?string
    {
        $text = is_string($value) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '') : '';

        return $text === '' ? null : mb_substr($text, 0, $length);
    }
}
