<?php

namespace Database\Factories;

use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoftwareLicense> */
class SoftwareLicenseFactory extends Factory
{
    public function definition(): array
    {
        return ['software_product_id' => SoftwareProduct::factory(), 'name' => 'License pack '.fake()->unique()->numerify('###'), 'license_type' => 'per_device', 'seats' => 10];
    }
}
