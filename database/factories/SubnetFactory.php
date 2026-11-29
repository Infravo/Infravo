<?php

namespace Database\Factories;

use App\Models\Subnet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subnet>
 */
class SubnetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Test network '.fake()->unique()->word(),
            'cidr' => '198.18.'.fake()->unique()->numberBetween(0, 255).'.0/24',
            'location' => null,
            'description' => null,
        ];
    }

    public function ipv6(): static
    {
        return $this->state(fn (): array => ['cidr' => '2001:db8:'.dechex(fake()->unique()->numberBetween(1, 65535)).'::/64']);
    }

    public function withAllocationRanges(array $ranges): static
    {
        return $this->state(fn (): array => ['allocation_ranges' => $ranges]);
    }
}
