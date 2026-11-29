<?php

namespace Database\Factories;

use App\Models\IntuneScriptExecution;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<IntuneScriptExecution> */
class IntuneScriptExecutionFactory extends Factory
{
    public function definition(): array
    {
        return ['workflow_wait_id' => fake()->uuid(), 'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'managed_device_id' => fake()->uuid(), 'script_policy_id' => fake()->uuid(), 'script_name' => 'Test-Remediation', 'status' => 'queued'];
    }
}
