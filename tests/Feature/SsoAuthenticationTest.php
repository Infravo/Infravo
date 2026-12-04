<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as OAuthUser;
use Mockery;
use Tests\TestCase;

class SsoAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private function configureProvider(bool $createUsers = false, ?string $newUserRole = null): void
    {
        config(['services.microsoft' => [
            'enabled' => true,
            'tenant' => '11111111-1111-1111-1111-111111111111',
            'client_id' => Str::uuid()->toString(),
            'client_secret' => Str::random(32),
            'redirect' => url('/app/oauth/callback/microsoft'),
            'create_users' => $createUsers,
            'new_user_role' => $newUserRole,
        ]]);
    }

    /** @param  array<string, mixed>  $graph  The Microsoft Graph profile behind the account, e.g. its mailbox address. */
    private function mockProviderUser(string $subject, string $email, array $graph = []): void
    {
        $oauthUser = (new OAuthUser)->setRaw($graph)->map(['id' => $subject, 'name' => 'SSO User', 'email' => $email]);
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->once()->andReturn($oauthUser);
        Socialite::shouldReceive('driver')->with('microsoft')->once()->andReturn($provider);
    }

    public function test_unconfigured_sso_is_hidden_and_unavailable(): void
    {
        $this->get('/app/login')->assertOk()->assertDontSee('Microsoft Entra ID');
        $this->get('/app/oauth/microsoft')->assertNotFound();
        $this->get('/app/oauth/callback/microsoft')->assertNotFound();
    }

    public function test_email_equality_does_not_link_or_register_an_account(): void
    {
        $this->configureProvider();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $subject = Str::uuid()->toString();
        $this->mockProviderUser($subject, $user->email);
        Log::spy();

        $this->get('/app/oauth/callback/microsoft')->assertRedirect('/app/login')
            ->assertSessionHas('filament-socialite-login-error', 'This Microsoft account has no access here. An administrator has to link it or grant it a role.');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('socialite_users', 0);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'SSO sign-in refused')
            && $context['subject'] === $subject && $context['email'] === $user->email)->once();
    }

    public function test_a_new_account_becomes_a_user_with_the_configured_role_at_its_first_sign_in(): void
    {
        $this->configureProvider(createUsers: true, newUserRole: 'panel_user');
        Role::findOrCreate('panel_user', 'web');
        $subject = Str::uuid()->toString();
        $this->mockProviderUser($subject, 'new.person@tenant.example', ['mail' => 'New.Person@example.test']);

        $this->get('/app/oauth/callback/microsoft')->assertRedirect('/app');

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(['SSO User', 'new.person@example.test'], [$user->name, $user->email]);
        $this->assertSame(['panel_user'], $user->getRoleNames()->all());
        $this->assertDatabaseHas('socialite_users', ['user_id' => $user->id, 'provider' => 'microsoft', 'provider_id' => $subject,
            'issuer' => 'https://login.microsoftonline.com/11111111-1111-1111-1111-111111111111/v2.0']);
    }

    public function test_a_new_user_without_a_configured_role_is_created_but_not_signed_in(): void
    {
        $this->configureProvider(createUsers: true);
        $this->mockProviderUser(Str::uuid()->toString(), 'new.person@example.test');

        $this->get('/app/oauth/callback/microsoft')->assertRedirect('/app/login')
            ->assertSessionHas('filament-socialite-login-error', 'This Microsoft account has no access here. An administrator has to link it or grant it a role.');

        $this->assertGuest();
        $this->assertSame([], User::sole()->getRoleNames()->all());
        $this->assertDatabaseCount('socialite_users', 1);
    }

    public function test_the_first_sign_in_links_an_existing_user_by_e_mail_and_keeps_the_roles(): void
    {
        $this->configureProvider(createUsers: true, newUserRole: 'support_user');
        $user = User::factory()->create(['email' => 'existing@example.test']);
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        Role::findOrCreate('support_user', 'web');
        $this->mockProviderUser(Str::uuid()->toString(), 'Existing@Example.test');

        $this->get('/app/oauth/callback/microsoft')->assertRedirect('/app');

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('users', 1);
        $this->assertSame(['panel_user'], $user->fresh()->getRoleNames()->all());
        $this->assertSame(1, $user->ssoIdentities()->count());
    }

    public function test_a_super_admin_or_an_already_linked_user_is_never_linked_by_e_mail(): void
    {
        $this->configureProvider(createUsers: true, newUserRole: 'panel_user');
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $linked = SsoIdentity::factory()->create();
        $linked->user->assignRole(Role::findOrCreate('panel_user', 'web'));

        foreach ([$admin->email, $linked->user->email] as $email) {
            $this->mockProviderUser(Str::uuid()->toString(), $email);
            $this->get('/app/oauth/callback/microsoft')->assertRedirect('/app/login');
            $this->assertGuest();
        }

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('socialite_users', 1);
    }

    public function test_a_linked_identity_without_a_panel_role_is_denied(): void
    {
        $this->configureProvider();
        $identity = SsoIdentity::factory()->create();
        $this->mockProviderUser($identity->provider_id, $identity->user->email);

        $this->get('/app/oauth/callback/microsoft')->assertRedirect('/app/login');
        $this->assertGuest();
        $this->assertFalse($identity->user->hasRole('super_admin'));
    }

    public function test_a_linked_authorized_identity_can_log_in_even_after_an_email_change(): void
    {
        $this->configureProvider();
        $identity = SsoIdentity::factory()->create();
        $identity->user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->mockProviderUser($identity->provider_id, 'changed@example.test');

        $this->get('/app/oauth/callback/microsoft')->assertRedirect('/app');
        $this->assertAuthenticatedAs($identity->user);
        $this->assertFalse($identity->user->hasRole('super_admin'));
    }

    public function test_an_identity_from_a_different_issuer_is_denied(): void
    {
        $this->configureProvider();
        $identity = SsoIdentity::factory()->create([
            'issuer' => 'https://login.microsoftonline.com/22222222-2222-2222-2222-222222222222/v2.0',
        ]);
        $identity->user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->mockProviderUser($identity->provider_id, $identity->user->email);

        $this->get('/app/oauth/callback/microsoft')->assertRedirect('/app/login');
        $this->assertGuest();
    }

    public function test_invalid_oauth_state_cannot_log_in(): void
    {
        $this->configureProvider();
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->once()->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('microsoft')->once()->andReturn($provider);

        $this->get('/app/oauth/callback/microsoft')
            ->assertRedirect('/app/login')
            ->assertSessionHas('filament-socialite-login-error');
        $this->assertGuest();
    }

    public function test_sso_linking_does_not_grant_roles_or_reassign_an_identity(): void
    {
        $this->configureProvider();
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $subject = Str::uuid()->toString();

        $this->artisan('infravo:link-sso', ['--user' => $user->id, '--subject' => $subject])->assertSuccessful();
        $this->artisan('infravo:link-sso', ['--user' => $otherUser->id, '--subject' => $subject])->assertFailed();

        $this->assertDatabaseCount('socialite_users', 1);
        $this->assertSame($user->id, SsoIdentity::query()->sole()->user_id);
        $this->assertCount(0, $user->roles);
    }
}
