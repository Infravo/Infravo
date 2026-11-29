<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Services\Advisories\AdvisoryMatcher;
use Database\Seeders\SoftwarePermissionsSeeder;
use Illuminate\Console\Command;
use Spatie\Permission\PermissionRegistrar;

class SyncItRolePermissions extends Command
{
    protected $signature = 'infravo:sync-it-role {--dry-run : Only show what would be added}';

    protected $description = 'Adds missing default permissions to the existing role "it" (only adds, never removes)';

    public function handle(): int
    {
        $role = Role::findOrCreate(AdvisoryMatcher::ALERT_ROLE, 'web');
        $missing = collect(SoftwarePermissionsSeeder::itPermissions())->reject(fn ($permission): bool => $role->hasPermissionTo($permission))->pluck('name');
        if ($missing->isEmpty()) {
            $this->info('The role "it" already has all default permissions.');

            return self::SUCCESS;
        }
        $this->line(($this->option('dry-run') ? 'Would add: ' : 'Added: ').$missing->implode(', '));
        if (! $this->option('dry-run')) {
            $role->givePermissionTo($missing->all());
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return self::SUCCESS;
    }
}
