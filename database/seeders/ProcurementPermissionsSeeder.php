<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class ProcurementPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['procurement_requester' => ['CreateOwn'], 'procurement_it' => ['Review', 'Create'], 'procurement_management' => ['Approve']] as $name => $actions) {
            $permissions = array_map(fn (string $action): Permission => Permission::findOrCreate($action.':ProcurementRequest', 'web'), $actions);
            $role = Role::findOrCreate($name, 'web');
            if ($role->wasRecentlyCreated) {
                $role->givePermissionTo($permissions);
            }
            if ($name === 'procurement_it') {
                $role->givePermissionTo('Create:ProcurementRequest');
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
