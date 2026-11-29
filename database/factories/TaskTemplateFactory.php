<?php

namespace Database\Factories;

use App\Models\TaskTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TaskTemplate> */
class TaskTemplateFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->words(3, true), 'kind' => 'other', 'items' => ['Step one', 'Step two']];
    }
}
