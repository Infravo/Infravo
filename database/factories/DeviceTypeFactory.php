<?php

namespace Database\Factories;

use App\Models\DeviceType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DeviceType> */
class DeviceTypeFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->words(3, true)];
    }
}
