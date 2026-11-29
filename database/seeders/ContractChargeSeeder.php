<?php

namespace Database\Seeders;

use App\ContractBilling;
use Illuminate\Database\Seeder;

class ContractChargeSeeder extends Seeder
{
    public function run(): void
    {
        app(ContractBilling::class)->synchronizeAll();
    }
}
