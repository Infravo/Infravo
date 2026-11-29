<?php

namespace Database\Seeders;

use App\DomainAccess;
use App\Models\Asset;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\DeviceHandover;
use App\Models\Task;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class OperationsPermissionsSeeder extends Seeder
{
    /** Add permission definitions only; no users, role grants or business/demo records. */
    public function run(): void
    {
        foreach (DomainAccess::MODELS as $model) {
            $actions = ['ViewAny', 'View', 'Create', 'Update', 'Delete'];
            if ($model === Task::class) {
                $actions[] = 'Reorder';
            }
            if (in_array($model, [Asset::class, Contract::class, BudgetLine::class], true)) {
                $actions[] = 'Import';
            }
            if (in_array($model, [Asset::class, Contract::class, BudgetExpense::class, DeviceHandover::class], true)) {
                $actions = [...$actions, 'UploadAttachment', 'DeleteAttachment'];
            }
            foreach ($actions as $action) {
                Permission::findOrCreate($action.':'.class_basename($model), 'web');
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
