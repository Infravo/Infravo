<?php

namespace Database\Factories;

use App\Models\DeviceHandover;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DeviceHandover> */
class DeviceHandoverFactory extends Factory
{
    public function definition(): array
    {
        return ['kind' => 'issue', 'recipient_name' => fake()->name(), 'handed_over_on' => today()->toDateString()];
    }
}
