<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetFactory extends Factory
{
    public function definition(): array
    {
        return ['year' => fake()->unique()->numberBetween(2000, 2100), 'name' => 'IT-Budget'];
    }
}
