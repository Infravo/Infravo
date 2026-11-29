<?php

namespace Database\Factories;

use App\Models\IntuneScript;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<IntuneScript> */
class IntuneScriptFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => 'Check inventory', 'script_content' => 'Get-ComputerInfo | Select-Object CsName',
            'run_as_account' => 'system', 'run_as_32_bit' => false, 'enabled' => true];
    }
}
