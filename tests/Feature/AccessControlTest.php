<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_baseline_panel_users_cannot_manage_roles_or_read_audit_logs(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $this->actingAs($user)->get('/infravo')->assertOk();
        $this->get('/infravo/shield/roles')->assertForbidden();
        $this->get('/infravo/activitylogs')->assertForbidden();
    }

    public function test_administrators_can_access_both_foundation_plugins(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($user)->get('/infravo/shield/roles')->assertOk();
        $this->get('/infravo/activitylogs')->assertOk();
    }

    public function test_explicit_read_permissions_allow_audit_access_without_role_management(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('ViewAny:Activity', 'web'));

        $this->actingAs($user)->get('/infravo/activitylogs')->assertOk();
        $this->get('/infravo/shield/roles')->assertForbidden();
    }

    public function test_seeding_is_idempotent_and_creates_no_accounts(): void
    {
        $this->seed();
        $this->seed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('roles', 12);
        foreach (['procurement_requester', 'procurement_it', 'procurement_management'] as $role) {
            $this->assertDatabaseHas('roles', ['name' => $role, 'guard_name' => 'web']);
        }
        $this->assertDatabaseHas('permissions', ['name' => 'ViewAny:Role']);
        $this->assertDatabaseHas('permissions', ['name' => 'ViewAny:Activity']);
    }
}
