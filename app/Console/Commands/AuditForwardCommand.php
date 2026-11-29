<?php

namespace App\Console\Commands;

use App\Services\Audit\SiemForwarder;
use Illuminate\Console\Command;
use Throwable;

class AuditForwardCommand extends Command
{
    protected $signature = 'audit:forward';

    protected $description = 'Forwards audit log entries that have not been sent yet to the SIEM';

    public function handle(SiemForwarder $forwarder): int
    {
        if (! SiemForwarder::enabled()) {
            $this->info('Forwarding to the SIEM is not enabled in the settings.');

            return self::SUCCESS;
        }
        try {
            $result = $forwarder->forwardPending();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info($result['sent'].' entries forwarded (up to number '.$result['last_seq'].').');

        return self::SUCCESS;
    }
}
