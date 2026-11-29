<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Packstub\Flow\Enums\RunStatus;
use Packstub\Flow\Models\WorkflowRun;

/**
 * @extends Factory<WorkflowRun>
 */
class WorkflowRunFactory extends Factory
{
    protected $model = WorkflowRun::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workflow_id' => WorkflowFactory::new(),
            'status' => RunStatus::Failed,
            'is_test' => false,
            'context' => [],
            'error' => 'Log entry from the test database',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ];
    }
}
