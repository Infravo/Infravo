<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class DocumentPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['document_reviewer' => ['Review'], 'document_approver' => ['Approve'], 'document_accounting' => ['Account']] as $name => $abilities) {
            $permissions = array_map(fn (string $ability): Permission => Permission::findOrCreate($ability.':DocumentApproval', 'web'), $abilities);
            $role = Role::findOrCreate($name, 'web');
            if ($role->wasRecentlyCreated) {
                $role->givePermissionTo($permissions);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
