<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskComment>
 */
class TaskCommentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'author_id' => User::factory(),
            'author_name' => fn (array $attributes): string => User::findOrFail($attributes['author_id'])->name,
            'body' => fake()->paragraph(),
        ];
    }

    public function richText(): static
    {
        return $this->state(fn (): array => [
            'body_format' => TaskComment::FORMAT_RICH,
            'body' => '<p>'.e(fake()->sentence()).'</p>',
        ]);
    }
}
