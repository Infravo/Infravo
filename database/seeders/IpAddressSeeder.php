<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class IpAddressSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'Import'] as $ability) {
            Permission::query()->firstOrCreate(['name' => $ability.':IpAddress', 'guard_name' => 'web']);
        }
    }
}
