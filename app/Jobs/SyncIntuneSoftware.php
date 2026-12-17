<?php

namespace App\Jobs;

use App\ApplicationSettings;
use App\Modules;
use App\Services\Advisories\AdvisoryMatcher;
use App\Services\Software\SoftwareInventory;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncIntuneSoftware implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Batches keep running until this many seconds have passed, well below the timeout. */
    public const int TIME_BUDGET_SECONDS = 100;

    public int $tries = 1;

    public int $timeout = 150;

    public int $uniqueFor = 600;

    public static function isEnabled(): bool
    {
        $settings = app(ApplicationSettings::class)->values();

        return (bool) $settings['software_sync_enabled'] && (bool) $settings['intune_enabled'] && filled($settings['intune_tenant_id']) && Modules::enabled('software');
    }

    public static function isRunning(string $tenant): bool
    {
        return Cache::has('intune:software-running:'.$tenant);
    }

    public function handle(SoftwareInventory $inventory, AdvisoryMatcher $matcher): void
    {
        if (! self::isEnabled()) {
            return;
        }
        $tenant = strtolower(app(ApplicationSettings::class)->values()['intune_tenant_id']);
        Cache::put('intune:software-running:'.$tenant, true, $this->timeout);
        $started = microtime(true);
        $changed = 0;
        try {
            do {
                $result = $inventory->sync();
                $changed += $result['changed'];
            } while ($result['failed'] === 0 && $result['devices'] === SoftwareInventory::BATCH_SIZE && microtime(true) - $started < self::TIME_BUDGET_SECONDS);
        } finally {
            Cache::forget('intune:software-running:'.$tenant);
        }
        if ($changed > 0) {
            $matcher->run();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $tenant = strtolower((string) (app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? ''));
        Cache::forget('intune:software-running:'.$tenant);
    }
}
