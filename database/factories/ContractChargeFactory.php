<?php

namespace Database\Factories;

use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Contract;
use Illuminate\Database\Eloquent\Factories\Factory;

class ContractChargeFactory extends Factory
{
    public function definition(): array
    {
        return ['contract_id' => Contract::factory(),
            'budget_line_id' => fn (array $attributes): int => BudgetLine::factory()->for(Contract::findOrFail($attributes['contract_id']))->for(Budget::factory()->state(['year' => 2026]))->create()->id,
            'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'due_on' => '2026-01-01',
            'expected_cents' => 2500, 'price_snapshot' => ['base_cents' => 2500], 'status' => 'scheduled'];
    }
}
