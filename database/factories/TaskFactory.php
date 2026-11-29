<?php

namespace Database\Factories;

use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Task> */
class TaskFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(4),
            'description' => null,
            'status' => 'todo',
            'priority' => 'normal',
            'assignee_id' => null,
            'due_on' => null,
        ];
    }
}
