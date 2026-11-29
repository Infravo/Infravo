<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class AssetFactory extends Factory
{
    public function definition(): array
    {
        return ['asset_tag' => fake()->unique()->bothify('AST-####??'), 'name' => fake()->word(), 'category' => 'client', 'status' => 'in_use'];
    }

    public function withNetworkDetails(): static
    {
        return $this->state(fn (): array => [
            'mac_address_lan' => fake()->macAddress(),
            'mac_address_wlan' => fake()->macAddress(),
            'mac_address_dock' => fake()->macAddress(),
            'network_name' => 'client-'.fake()->numerify('####'),
            'included_accessories' => 'Netzteil, Dockingstation',
        ]);
    }

    public function withWindowsProductKey(): static
    {
        return $this->state(fn (): array => ['windows_product_key' => 'AAAAA-BBBBB-CCCCC-DDDDD-EEEEE']);
    }
}
