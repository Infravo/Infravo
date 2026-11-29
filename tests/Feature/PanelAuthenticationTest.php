<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\ApplicationSetting;
use App\Models\Role;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\Pages\EditProfile;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PanelAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_is_available_and_guests_are_redirected(): void
    {
        $this->get('/infravo/login')->assertOk()->assertSee('Infravo');
        $this->get('/infravo')->assertRedirect('/infravo/login');
    }

    public function test_an_explicit_administrator_can_log_in(): void
    {
        $password = Str::random(24);
        $user = User::factory()->create(['password' => $password]);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => $password])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect('/infravo');

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_user_without_a_panel_role_cannot_log_in(): void
    {
        $password = Str::random(24);
        $user = User::factory()->create(['password' => $password]);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => $password])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();
    }

    public function test_error_pages_are_shown_in_german(): void
    {
        app(ApplicationSettings::class)->save(User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web')), ['default_locale' => 'de'], (int) (ApplicationSetting::find(1)?->revision ?? 0));
        app()->forgetInstance(ApplicationSettings::class);

        $this->get('/does-not-exist')->assertNotFound()->assertSee('Seite nicht gefunden')->assertDontSee('Not Found');
    }

    public function test_profile_passwords_follow_the_same_minimum_length_as_user_administration(): void
    {
        $user = User::factory()->create(['password' => 'aktuelles-passwort']);
        $user->assignRole(Role::findOrCreate('support_user', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('support'));

        Livewire::test(EditProfile::class)
            ->fillForm(['password' => 'kurz-123', 'passwordConfirmation' => 'kurz-123', 'currentPassword' => 'aktuelles-passwort'])
            ->call('save')
            ->assertHasFormErrors(['password']);
        $this->assertTrue(Hash::check('aktuelles-passwort', $user->fresh()->password));

        Livewire::test(EditProfile::class)
            ->fillForm(['password' => 'ein-langes-passwort', 'passwordConfirmation' => 'ein-langes-passwort', 'currentPassword' => 'aktuelles-passwort'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue(Hash::check('ein-langes-passwort', $user->fresh()->password));
    }

    public function test_a_password_login_with_an_authenticator_app_requires_the_current_code(): void
    {
        $user = User::factory()->create(['password' => 'ein-langes-passwort']);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $authentication = AppAuthentication::make();
        $user->saveAppAuthenticationSecret($authentication->generateSecret());
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        $login = Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'ein-langes-passwort'])
            ->call('authenticate')
            ->assertHasNoFormErrors();
        $this->assertGuest();

        $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
        $this->assertGuest();

        $login->set('data.multiFactor.app.code', $authentication->getCurrentCode($user))->call('authenticate')->assertRedirect('/infravo');
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_administrator_can_reset_another_users_authenticator_app(): void
    {
        $administrator = User::factory()->create();
        $administrator->assignRole(Role::findOrCreate('super_admin', 'web'));
        $administrator->saveAppAuthenticationSecret(AppAuthentication::make()->generateSecret());
        $user = User::factory()->create();
        $user->saveAppAuthenticationSecret(AppAuthentication::make()->generateSecret());
        $user->saveAppAuthenticationRecoveryCodes(['code-1', 'code-2']);
        $this->actingAs($administrator);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        Livewire::test(EditUser::class, ['record' => $administrator->id])->assertActionHidden('resetMultiFactorAuthentication');
        Livewire::test(EditUser::class, ['record' => $user->id])->callAction('resetMultiFactorAuthentication');

        $user->refresh();
        $this->assertNull($user->getAppAuthenticationSecret());
        $this->assertNull($user->getAppAuthenticationRecoveryCodes());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'access', 'event' => 'mfa_reset', 'subject_id' => $user->id, 'causer_id' => $administrator->id]);
    }
}
