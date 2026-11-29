<?php

namespace Database\Factories;

use App\Models\SsoIdentity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SsoIdentity>
 */
class SsoIdentityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'microsoft',
            'issuer' => 'https://login.microsoftonline.com/11111111-1111-1111-1111-111111111111/v2.0',
            'provider_id' => fake()->uuid(),
        ];
    }
}
