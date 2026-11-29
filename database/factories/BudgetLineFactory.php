<?php

namespace Database\Factories;

use App\Models\Budget;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetLineFactory extends Factory
{
    public function definition(): array
    {
        return ['budget_id' => Budget::factory(), 'code' => fake()->unique()->bothify('POS-####??'), 'name' => fake()->word(), 'category' => 'other', 'planned_cents' => 100000];
    }
}
