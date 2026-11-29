<?php

namespace App\Jobs;

use App\Services\Audit\SiemForwarder;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ForwardAuditLog implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public int $uniqueFor = 60;

    /** Bundles the events of a request into one run; a per-minute schedule catches up on failures. */
    public static function dispatchIfEnabled(): void
    {
        if (SiemForwarder::enabled()) {
            self::dispatch()->delay(now()->addSeconds(3));
        }
    }

    public function handle(SiemForwarder $forwarder): void
    {
        if (SiemForwarder::enabled()) {
            $forwarder->forwardPending();
        }
    }
}
