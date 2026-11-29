<?php

namespace Database\Seeders;

use App\Models\JobTitle;
use App\Models\User;
use Illuminate\Database\Seeder;

class JobTitleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! JobTitle::where('name', 'Head of department')->exists()) {
            $actor = User::whereHas('roles', fn ($roles) => $roles->where('name', 'super_admin'))->firstOrFail();
            (new JobTitle)->saveForAdministration($actor, ['name' => 'Head of department', 'approval_limit_eur' => '2500.00']);
        }
    }
}
