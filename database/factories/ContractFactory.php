<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ContractFactory extends Factory
{
    public function definition(): array
    {
        return ['contract_number' => fake()->unique()->bothify('CTR-####??'), 'name' => fake()->word(), 'provider' => 'Test provider', 'type' => 'subscription', 'status' => 'active', 'starts_on' => '2026-01-01', 'billing_interval' => 'monthly', 'amount_cents' => 2999, 'notice_months' => 1, 'renewal_months' => 0];
    }
}
