<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class SubnetSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $ability) {
            Permission::query()->firstOrCreate(['name' => $ability.':Subnet', 'guard_name' => 'web']);
        }
    }
}
