<?php

namespace Database\Factories;

use App\Models\SecurityAdvisory;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoftwareAdvisoryMatch> */
class SoftwareAdvisoryMatchFactory extends Factory
{
    public function definition(): array
    {
        return ['software_product_id' => SoftwareProduct::factory(), 'security_advisory_id' => SecurityAdvisory::factory(),
            'matched_product_name' => 'Example product', 'score' => 100, 'status' => 'open'];
    }
}
