<?php

namespace Database\Seeders;

use App\ApplicationSettings;
use App\Models\ApplicationSetting;
use App\Models\User;
use Illuminate\Database\Seeder;

class ApplicationSettingSeeder extends Seeder
{
    public function run(): void
    {
        $actor = User::whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->first();
        if ($actor !== null && ! ApplicationSetting::whereKey(1)->exists()) {
            app(ApplicationSettings::class)->save($actor, [], 0);
        }
    }
}
