<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditTrail;
use App\Services\Audit\AuditVerifier;
use Illuminate\Console\Command;

class AuditVerifyCommand extends Command
{
    protected $signature = 'audit:verify';

    protected $description = 'Checks the hash chain of the audit log for changes and gaps';

    public function handle(AuditVerifier $verifier): int
    {
        $result = $verifier->verify();
        AuditTrail::record($result['ok'] ? 'audit.verified' : 'audit.integrity_failed', $result['ok'] ? 'Audit log integrity verified' : 'Audit log integrity violation detected', [
            'category' => 'audit', 'severity' => $result['ok'] ? 'info' : 'critical', 'actor' => null, 'properties' => ['checked' => $result['checked'], 'failure' => $result['failure']],
        ]);
        if ($result['ok']) {
            $this->info($result['checked'].' entries checked, the hash chain is unchanged.');

            return self::SUCCESS;
        }
        $this->error('Hash chain broken from entry '.$result['failure']['seq'].': '.$result['failure']['reason']);

        return self::FAILURE;
    }
}
