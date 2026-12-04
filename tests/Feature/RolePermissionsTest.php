<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\ProcurementApproval;
use App\SupportAccess;
use BezhanSalleh\FilamentShield\FilamentShield;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spiggle\DynamicFields\Licensing\Filament\Pages\ManageSpiggleLicenses;
use Tests\TestCase;

/** Roles created in the role editor must work exactly as configured, without one of the built-in role names. */
class RolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    /** @param  list<string>  $permissions */
    private function userWithCustomRole(array $permissions, string $password = 'correct-horse-battery'): User
    {
        $role = Role::findOrCreate('custom_'.md5(implode(',', $permissions)), 'web');
        $role->syncPermissions(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));
        $user = User::factory()->create(['password' => $password]);
        $user->assignRole($role);

        return $user;
    }

    /** @return list<string> Every permission the role editor offers. */
    private function offeredPermissions(): array
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $shield = app(FilamentShield::class);
        $keys = collect();
        foreach ($shield->getResources() as $resource) {
            $keys = $keys->merge(array_column($resource['permissions'], 'key'));
        }
        foreach ($shield->getPages() as $page) {
            $keys = $keys->merge(array_keys($page['permissions']));
        }

        return $keys->merge(array_keys($shield->getCustomPermissions() ?? []))->unique()->values()->all();
    }

    public function test_a_custom_role_with_an_it_permission_signs_in_to_the_it_app_only(): void
    {
        $user = $this->userWithCustomRole(['ViewAny:Asset', 'View:Asset']);

        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'correct-horse-battery'])->call('authenticate')->assertHasNoErrors();
        $this->assertAuthenticatedAs($user);
        $this->get('/app/assets')->assertOk();
        $this->get('/app/contracts')->assertForbidden();
        $this->assertFalse($user->canAccessPanel(Filament::getPanel('support')));
    }

    public function test_a_custom_role_with_support_portal_permissions_opens_the_support_portal_only(): void
    {
        $user = $this->userWithCustomRole(['ViewOwn:SupportTicket', 'CreateOwn:SupportTicket']);

        $this->assertTrue($user->canAccessPanel(Filament::getPanel('support')));
        $this->assertFalse($user->canAccessPanel(Filament::getPanel('infravo')));
        $this->assertTrue(SupportAccess::canCreateOwn($user));
    }

    public function test_every_permission_offered_in_the_role_editor_takes_effect(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = $this->userWithCustomRole($this->offeredPermissions());
        $denied = [];
        Gate::after(function (mixed $actor, string $ability, mixed $result) use (&$denied): void {
            if ($result !== true && str_contains($ability, ':')) {
                $denied[$ability] = true;
            }
        });
        $this->actingAs($user);
        $panel = Filament::getPanel('infravo');
        $superAdminOnly = ['UserResource', 'RoleResource', 'JobTitleResource', 'WorkflowResource', 'SecretResource', 'IntuneScriptResource', 'CustomFieldResource',
            'Settings', 'FileManager', 'LogsExplorer', 'WorkflowRuns'];
        $blocked = [];

        foreach ($panel->getResources() as $resource) {
            foreach (['index', 'create'] as $page) {
                if ($resource::hasPage($page) && $this->get($resource::getUrl($page, panel: 'infravo'))->status() !== 200) {
                    $blocked[] = class_basename($resource);
                }
            }
        }
        // The licence page of the custom fields plugin only opens with installed add-ons, which Infravo has none of.
        foreach (array_diff($panel->getPages(), [ManageSpiggleLicenses::class]) as $page) {
            if ($this->get($page::getUrl(panel: 'infravo'))->status() !== 200) {
                $blocked[] = class_basename($page);
            }
        }

        $this->assertEqualsCanonicalizing($superAdminOnly, array_values(array_unique($blocked)));
        $this->assertSame([], array_keys($denied), 'Permissions checked by the application but not offered in the role editor.');
    }

    public function test_master_data_follows_the_role_permissions(): void
    {
        $reader = $this->userWithCustomRole(['ViewAny:Department', 'View:Department']);
        $editor = $this->userWithCustomRole(['ViewAny:Department', 'View:Department', 'Create:Department', 'Update:Department']);
        $department = Department::factory()->create();

        $this->assertTrue($reader->can('viewAny', Department::class));
        $this->assertFalse($reader->can('create', Department::class));
        $this->assertTrue($editor->can('create', Department::class) && $editor->can('update', $department));
        $this->assertFalse($editor->can('delete', $department));
        $this->assertFalse($this->userWithCustomRole(['ViewAny:Asset'])->can('viewAny', Department::class));
        $this->actingAs($reader)->get('/app/departments')->assertOk();
    }

    public function test_roles_can_be_read_but_only_super_admins_change_roles_users_and_settings(): void
    {
        $user = $this->userWithCustomRole(['ViewAny:Role', 'View:Role', 'Create:Role', 'Update:Role', 'ViewAny:User', 'ViewAny:Asset']);
        $role = Role::findOrCreate('it', 'web');

        $this->assertTrue($user->can('view', $role));
        $this->assertFalse($user->can('update', $role) || $user->can('create', Role::class) || $user->can('delete', $role));
        $this->actingAs($user);
        $this->get('/app/shield/roles')->assertOk();
        $this->get('/app/shield/roles/create')->assertForbidden();
        $this->get('/app/users')->assertForbidden();
        $this->get('/app/settings')->assertRedirect(url('/app/shield/roles'));
    }

    public function test_approvers_come_from_the_approval_permissions_not_from_role_names(): void
    {
        $supportApprover = $this->userWithCustomRole(['Approve:SupportTicket']);
        $procurementApprover = $this->userWithCustomRole(['Approve:ProcurementRequest']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->assertTrue(SupportAccess::isApprover($supportApprover));
        $this->assertTrue(ProcurementApproval::hasRole($procurementApprover));
        $this->assertFalse(SupportAccess::isApprover($admin));
        $this->assertFalse(ProcurementApproval::hasRole($admin));
    }
}
