<?php

namespace App\Jobs;

use App\ApplicationSettings;
use App\Services\Advisories\AdvisoryMatcher;
use App\Services\Software\SoftwareInventory;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncIntuneSoftware implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public int $uniqueFor = 600;

    public static function isEnabled(): bool
    {
        $settings = app(ApplicationSettings::class)->values();

        return (bool) $settings['software_sync_enabled'] && (bool) $settings['intune_enabled'] && filled($settings['intune_tenant_id']);
    }

    public function handle(SoftwareInventory $inventory, AdvisoryMatcher $matcher): void
    {
        if (! self::isEnabled()) {
            return;
        }
        $result = $inventory->sync();
        if ($result['changed'] > 0) {
            $matcher->run();
        }
    }
}
