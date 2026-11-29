<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ActivityLoggingTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_changes_are_audited_without_passwords(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $user->update(['name' => 'Geänderter Name', 'password' => Str::random(24)]);
        $activity = Activity::query()->where('event', 'updated')->sole();

        $this->assertSame($user->id, $activity->causer_id);
        $this->assertSame('Geänderter Name', $activity->attribute_changes['attributes']['name']);
        $this->assertArrayNotHasKey('password', $activity->attribute_changes['attributes']);
        $this->assertArrayNotHasKey('password', $activity->attribute_changes['old']);
    }

    public function test_password_only_changes_do_not_enter_the_audit_log(): void
    {
        $user = User::factory()->create();
        $before = Activity::count();
        $user->update(['password' => Str::random(24)]);

        $this->assertSame($before, Activity::count());
    }

    public function test_role_and_permission_assignments_and_revocations_are_audited(): void
    {
        $user = User::factory()->create();
        $role = Role::findOrCreate('panel_user', 'web');
        $permission = Permission::findOrCreate('ViewAny:Activity', 'web');
        $this->actingAs($user);

        $user->assignRole($role);
        $user->removeRole($role);
        $role->givePermissionTo($permission);
        $role->revokePermissionTo($permission);

        foreach (['role_attached', 'role_detached', 'permission_attached', 'permission_detached'] as $event) {
            $this->assertDatabaseHas('activity_log', ['event' => $event, 'causer_id' => $user->id]);
        }
    }
}
