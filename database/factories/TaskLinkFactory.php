<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskLink>
 */
class TaskLinkFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_id' => Task::factory(),
            'target_id' => Task::factory(),
            'type' => 'blocker',
        ];
    }
}
