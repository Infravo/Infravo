<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\Contract;
use App\Models\DeviceHandover;
use App\Models\ExternalServiceProvider;
use App\Models\Role;
use App\Models\SoftwareProduct;
use App\Services\Advisories\AdvisoryMatcher;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class SoftwarePermissionsSeeder extends Seeder
{
    /** @return list<Permission> Default permissions of the IT role; missing permissions are created. */
    public static function itPermissions(): array
    {
        $permissions = [];
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $action) {
            $permissions[] = Permission::findOrCreate($action.':'.class_basename(SoftwareProduct::class), 'web');
        }
        foreach ([Asset::class, Contract::class, ExternalServiceProvider::class] as $model) {
            foreach (['ViewAny', 'View'] as $action) {
                $permissions[] = Permission::findOrCreate($action.':'.class_basename($model), 'web');
            }
        }
        foreach (['ViewAny', 'View'] as $action) {
            $permissions[] = Permission::findOrCreate($action.':DirectoryUser', 'web');
        }
        foreach (['ViewAny', 'View', 'Create', 'Update', 'UploadAttachment'] as $action) {
            $permissions[] = Permission::findOrCreate($action.':'.class_basename(DeviceHandover::class), 'web');
        }

        return $permissions;
    }

    /** Creates the software permissions and the IT role (manage software, read devices and contracts, keep handover protocols); existing roles are left unchanged. */
    public function run(): void
    {
        $permissions = self::itPermissions();
        $role = Role::findOrCreate(AdvisoryMatcher::ALERT_ROLE, 'web');
        if ($role->wasRecentlyCreated) {
            $role->givePermissionTo($permissions);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
