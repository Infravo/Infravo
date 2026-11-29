<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\PermissionRegistrar;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        Role::findOrCreate('super_admin', 'web');
        Role::findOrCreate('panel_user', 'web');

        $this->call([DeviceTypeSeeder::class, SubnetSeeder::class, IpAddressSeeder::class]);

        Artisan::call('shield:generate', [
            '--all' => true,
            '--panel' => 'infravo',
            '--option' => 'permissions',
            '--no-interaction' => true,
        ]);

        $this->call(OperationsPermissionsSeeder::class);
        $this->call(SupportPermissionsSeeder::class);
        $this->call(ProcurementPermissionsSeeder::class);
        $this->call(DocumentPermissionsSeeder::class);
        $this->call(SoftwarePermissionsSeeder::class);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
