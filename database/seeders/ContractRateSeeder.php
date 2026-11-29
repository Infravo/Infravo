<?php

namespace Database\Seeders;

use App\Models\Contract;
use App\Models\ContractRate;
use Illuminate\Database\Seeder;

class ContractRateSeeder extends Seeder
{
    public function run(): void
    {
        Contract::where('automatic_expenses', true)->whereDoesntHave('rates')->eachById(function (Contract $contract): void {
            ContractRate::create(['contract_id' => $contract->id, 'effective_on' => $contract->billing_anchor_on ?: $contract->starts_on,
                'cost_model' => 'fixed', 'base_cents' => $contract->amount_cents]);
        });
    }
}
