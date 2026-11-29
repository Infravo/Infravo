<?php

namespace Database\Factories;

use App\Models\Budget;
use App\Models\BudgetLine;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetExpenseFactory extends Factory
{
    public function definition(): array
    {
        return ['budget_line_id' => BudgetLine::factory()->for(Budget::factory()->state(['year' => 2026])), 'name' => fake()->word(), 'spent_on' => '2026-06-01', 'amount_cents' => 10000];
    }
}
