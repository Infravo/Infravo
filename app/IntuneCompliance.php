<?php

namespace App;

use App\Models\Asset;
use App\Models\IntuneDevice;
use Illuminate\Support\Carbon;

/** Evaluates the synchronized Intune device data for the dashboard and device filters. */
final class IntuneCompliance
{
    public const array CHECKS = [
        'noncompliant' => 'Not compliant',
        'unencrypted' => 'Not encrypted',
        'stale' => 'Not seen for more than 30 days',
        'low_storage' => 'Storage almost full (less than 10 % free)',
    ];

    public const int STALE_DAYS = 30;

    public static function enabled(): bool
    {
        $settings = app(ApplicationSettings::class)->values();

        return (bool) $settings['intune_enabled'] && filled($settings['intune_tenant_id']);
    }

    /** @return array<string, list<int>> Device IDs per check (Intune devices, not inventory IDs) */
    public static function findings(): array
    {
        $findings = array_fill_keys(array_keys(self::CHECKS), []);
        $cutoff = now()->subDays(self::STALE_DAYS);
        $devices = IntuneDevice::where('tenant_id', strtolower(app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? ''))
            ->where('is_present', true)->get(['id', 'asset_id', 'data']);
        foreach ($devices as $device) {
            $data = $device->data ?? [];
            $failed = [
                'noncompliant' => ($data['complianceState'] ?? null) === 'noncompliant',
                'unencrypted' => ($data['isEncrypted'] ?? null) === false,
                'stale' => filled($data['lastSyncDateTime'] ?? null) && Carbon::parse($data['lastSyncDateTime'])->lt($cutoff),
                'low_storage' => (int) ($data['totalStorageSpaceInBytes'] ?? 0) > 0 && isset($data['freeStorageSpaceInBytes'])
                    && (int) $data['freeStorageSpaceInBytes'] * 10 < (int) $data['totalStorageSpaceInBytes'],
            ];
            foreach (array_keys(array_filter($failed)) as $check) {
                $findings[$check][] = $device->id;
            }
        }

        return $findings;
    }

    /** @return array{devices:int, counts: array<string,int>, unlinked:int} */
    public static function summary(): array
    {
        abort_unless(DomainAccess::canRead(Asset::class), 403);
        $tenant = strtolower(app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? '');
        $present = IntuneDevice::where('tenant_id', $tenant)->where('is_present', true);

        return ['devices' => (clone $present)->count(), 'counts' => array_map('count', self::findings()), 'unlinked' => (clone $present)->whereNull('asset_id')->count()];
    }

    /** @return list<int> Inventory IDs of the devices with this issue */
    public static function assetIds(string $check): array
    {
        if ($check === 'no_intune') {
            return Asset::query()->where('status', 'in_use')->where('category', 'client')->whereDoesntHave('intuneDevice')->pluck('id')->all();
        }

        return IntuneDevice::whereIn('id', self::findings()[$check] ?? [])->whereNotNull('asset_id')->pluck('asset_id')->all();
    }
}
