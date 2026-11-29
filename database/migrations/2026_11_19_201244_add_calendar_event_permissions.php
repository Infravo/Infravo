<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the permissions for own calendar events. Roles that may view or edit tasks
 * get the same permissions for events, so the calendar works without maintaining roles.
 */
return new class extends Migration
{
    private const array ACTIONS = ['ViewAny', 'View', 'Create', 'Update', 'Delete'];

    public function up(): void
    {
        foreach (self::ACTIONS as $action) {
            $permission = Permission::findOrCreate($action.':CalendarEvent', 'web');
            Role::query()->where('guard_name', 'web')->whereHas('permissions', fn ($query) => $query->where('name', $action.':Task'))
                ->each(fn (Role $role) => $role->givePermissionTo($permission));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_map(fn (string $action): string => $action.':CalendarEvent', self::ACTIONS))->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
