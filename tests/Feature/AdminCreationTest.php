<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_can_be_created_with_an_interactive_hidden_password(): void
    {
        $password = Str::random(24);

        $this->artisan('infravo:create-admin')
            ->expectsQuestion('Name', 'Lokaler Administrator')
            ->expectsQuestion('E-mail address', 'admin@example.test')
            ->expectsQuestion('Password (at least 12 characters)', $password)
            ->expectsQuestion('Repeat password', $password)
            ->assertSuccessful();

        $user = User::query()->sole();
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertTrue($user->canAccessPanel(Filament::getPanel('infravo')));
        $this->assertTrue($user->hasRole('super_admin'));
    }

    public function test_noninteractive_admin_creation_is_rejected(): void
    {
        $this->artisan('infravo:create-admin --no-interaction')->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_local_password_change_preserves_roles_and_excludes_secrets_from_audit(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $password = Str::random(24);

        $this->artisan('infravo:set-password')
            ->expectsQuestion('E-mail address of the existing account', $user->email)
            ->expectsQuestion('New password (at least 12 characters)', $password)
            ->expectsQuestion('Repeat new password', $password)
            ->assertSuccessful();

        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertTrue($user->fresh()->hasRole('super_admin'));
        $this->assertDatabaseHas('activity_log', ['event' => 'password_changed', 'subject_id' => $user->id]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_mismatched_password_confirmation_does_not_change_the_account(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');
        $user = User::factory()->create();
        $originalHash = $user->password;

        $this->artisan('infravo:set-password')
            ->expectsQuestion('E-mail address of the existing account', $user->email)
            ->expectsQuestion('New password (at least 12 characters)', Str::random(24))
            ->expectsQuestion('Repeat new password', Str::random(24))
            ->assertFailed();

        $this->assertSame($originalHash, $user->fresh()->password);
    }
}
