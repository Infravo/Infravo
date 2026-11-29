<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Packstub\Flow\Models\Secret;

/**
 * @extends Factory<Secret>
 */
class SecretFactory extends Factory
{
    protected $model = Secret::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fake()->unique()->slug(),
            'value' => 'test-only-value',
            'description' => 'Isolated test record',
        ];
    }
}
