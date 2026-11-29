<?php

namespace Database\Factories;

use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExternalServiceContact> */
class ExternalServiceContactFactory extends Factory
{
    public function definition(): array
    {
        return ['external_service_provider_id' => ExternalServiceProvider::factory(), 'name' => fake()->name(), 'role' => null, 'email' => null, 'phone' => null, 'mobile' => null, 'note' => null];
    }
}
