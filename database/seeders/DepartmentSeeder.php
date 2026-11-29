<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\Department;
use Illuminate\Database\Seeder;

class DepartmentSeeder extends Seeder
{
    public function run(): void
    {
        Asset::query()->whereNotNull('department')->distinct()->pluck('department')->each(function (string $name): void {
            if (filled(trim($name))) {
                Department::firstOrCreate(['name' => trim($name)], ['cost_center' => mb_substr(trim($name), 0, 120)]);
            }
        });
    }
}
