<?php

namespace Database\Factories;

use App\Models\Contract;
use Illuminate\Database\Eloquent\Factories\Factory;

class ContractRateFactory extends Factory
{
    public function definition(): array
    {
        return ['contract_id' => Contract::factory(), 'effective_on' => '2026-01-01', 'cost_model' => 'fixed', 'base_cents' => 2500, 'unit_cents' => 0, 'quantity' => 0];
    }
}
