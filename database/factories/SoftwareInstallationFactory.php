<?php

namespace Database\Factories;

use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoftwareInstallation> */
class SoftwareInstallationFactory extends Factory
{
    public function definition(): array
    {
        return ['software_product_id' => SoftwareProduct::factory(), 'version' => fake()->numerify('#.#.#'), 'source' => 'manual'];
    }
}
