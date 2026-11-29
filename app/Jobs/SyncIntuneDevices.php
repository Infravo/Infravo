<?php

namespace App\Jobs;

use App\ApplicationSettings;
use App\Services\Intune\Inventory;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncIntuneDevices implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 1800;

    public static function isDueForScheduledSync(): bool
    {
        $settings = app(ApplicationSettings::class)->values();
        if (! $settings['intune_enabled'] || blank($settings['intune_tenant_id'])) {
            return false;
        }
        $last = Cache::get('intune:sync-job:'.strtolower($settings['intune_tenant_id']));

        return $last === null || Carbon::parse($last['at'])->lte(now()->subMinutes((int) $settings['intune_sync_interval_minutes']));
    }

    public function handle(Inventory $inventory): void
    {
        $this->status('running');
        try {
            $inventory->sync();
            $this->status('completed');
        } catch (Throwable $exception) {
            $this->status('failed');
            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->status('failed');
    }

    private function status(string $status): void
    {
        $tenant = strtolower(app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? '');
        if ($tenant !== '') {
            Cache::put('intune:sync-job:'.$tenant, ['status' => $status, 'at' => now()->toIso8601String()], now()->addDay());
        }
    }
}
