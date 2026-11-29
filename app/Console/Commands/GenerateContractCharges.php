<?php

namespace App\Console\Commands;

use App\ContractBilling;
use Illuminate\Console\Command;

class GenerateContractCharges extends Command
{
    protected $signature = 'contracts:sync-charges';

    protected $description = 'Updates payment schedules and creates due expected contract expenses';

    public function handle(ContractBilling $billing): int
    {
        $this->info($billing->synchronizeAll().' expected expenses created.');

        return self::SUCCESS;
    }
}
