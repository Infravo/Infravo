<?php

namespace Database\Factories;

use App\Models\ExternalServiceProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExternalServiceProvider> */
class ExternalServiceProviderFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->company(), 'specialty' => null, 'email' => null, 'phone' => null, 'website' => null, 'address' => null, 'note' => null];
    }
}
