<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class SupportPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            'support_user' => ['ViewOwn', 'CreateOwn', 'CommentOwn'],
            'support_agent' => ['ViewAny', 'View', 'Create', 'Update', 'Comment'],
            'support_approver' => ['Approve'],
        ];
        foreach ($roles as $name => $actions) {
            $permissions = [];
            foreach ($actions as $action) {
                $permissions[] = Permission::findOrCreate($action.':SupportTicket', 'web');
            }
            $role = Role::findOrCreate($name, 'web');
            if ($role->wasRecentlyCreated) {
                $role->givePermissionTo($permissions);
            }
            if ($name === 'support_agent') {
                $role->givePermissionTo('Create:SupportTicket');
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
