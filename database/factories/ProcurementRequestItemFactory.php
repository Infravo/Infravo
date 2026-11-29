<?php

namespace Database\Factories;

use App\Models\ProcurementRequestItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProcurementRequestItem> */
class ProcurementRequestItemFactory extends Factory
{
    /** Input for ProcurementRequest::open/revise; individual positions cannot be saved independently. */
    public function definition(): array
    {
        return ['category' => 'service', 'description' => fake()->sentence(3), 'quantity' => '1.00', 'unit_price_eur' => '100.00', 'unit' => 'Stk', 'vendor_name' => fake()->company()];
    }
}
