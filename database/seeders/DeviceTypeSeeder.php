<?php

namespace Database\Seeders;

use App\Models\DeviceType;
use Illuminate\Database\Seeder;

class DeviceTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach (DeviceType::DEFAULTS as $code => $name) {
            if (! DeviceType::query()->where('code', $code)->exists()) {
                $type = new DeviceType(['name' => $name]);
                $type->code = $code;
                $type->save();
            }
        }
    }
}
