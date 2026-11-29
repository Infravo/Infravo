<?php

namespace Database\Factories;

use App\Models\InvoiceRoutingRule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InvoiceRoutingRule> */
class InvoiceRoutingRuleFactory extends Factory
{
    public function definition(): array
    {
        return ['supplier_name' => fake()->unique()->company(), 'context' => 'hosting', 'source_currency' => 'EUR',
            'approver_id' => User::factory(), 'cost_center' => 'IT-100', 'active' => true];
    }
}
