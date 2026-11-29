<?php

namespace Database\Factories;

use App\Models\SoftwareProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoftwareProduct> */
class SoftwareProductFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->words(2, true), 'vendor' => fake()->company()];
    }

    public function fromIntune(): static
    {
        return $this->state(['source' => 'intune']);
    }
}
