<?php

namespace Database\Factories;

use App\Models\IntuneDevice;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<IntuneDevice> */
class IntuneDeviceFactory extends Factory
{
    public function definition(): array
    {
        return ['tenant_id' => '11111111-1111-4111-8111-111111111111', 'managed_device_id' => fake()->uuid(),
            'data' => ['deviceName' => 'CLIENT-01', 'operatingSystem' => 'Windows', 'serialNumber' => fake()->unique()->bothify('SN-########')],
            'synced_at' => now(), 'is_present' => true];
    }
}
