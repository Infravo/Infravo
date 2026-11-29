<?php

namespace Database\Factories;

use App\IpNetwork;
use App\Models\IpAddress;
use App\Models\Subnet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IpAddress>
 */
class IpAddressFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subnet_id' => Subnet::factory(),
            'address' => function (array $attributes): string {
                $subnet = Subnet::findOrFail($attributes['subnet_id']);
                $network = IpNetwork::subnet($subnet->cidr);
                $packed = $network['network'];
                $packed[strlen($packed) - 1] = chr(fake()->numberBetween(1, 254));

                return inet_ntop($packed);
            },
            'status' => 'available',
            'allocation_type' => null,
            'mac_address' => null,
            'note' => null,
        ];
    }

    public function withMacAddress(): static
    {
        return $this->state(fn (): array => ['mac_address' => fake()->macAddress()]);
    }
}
