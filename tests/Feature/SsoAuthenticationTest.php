<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function configureProvider(): void
    {
        config(['services.microsoft' => [
            'enabled' => true,
            'tenant' => '11111111-1111-1111-1111-111111111111',
            'client_id' => Str::uuid()->toString(),
            'client_secret' => Str::random(32),
            'redirect' => url('/infravo/oauth/callback/microsoft'),
        ]]);
    }

    private function mockProviderUser(string $subject, string $email): void
    {
        $oauthUser = (new OAuthUser)->map(['id' => $subject, 'name' => 'SSO User', 'email' => $email]);
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->once()->andReturn($oauthUser);
        Socialite::shouldReceive('driver')->with('microsoft')->once()->andReturn($provider);
    }

    public function test_unconfigured_sso_is_hidden_and_unavailable(): void
    {
        $this->get('/infravo/login')->assertOk()->assertDontSee('Microsoft Entra ID');
        $this->get('/infravo/oauth/microsoft')->assertNotFound();
        $this->get('/infravo/oauth/callback/microsoft')->assertNotFound();
    }

    public function test_email_equality_does_not_link_or_register_an_account(): void
    {
        $this->configureProvider();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->mockProviderUser(Str::uuid()->toString(), $user->email);

        $this->get('/infravo/oauth/callback/microsoft')->assertRedirect('/infravo/login');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('socialite_users', 0);
    }

    public function test_a_linked_identity_without_a_panel_role_is_denied(): void
    {
        $this->configureProvider();
        $identity = SsoIdentity::factory()->create();
        $this->mockProviderUser($identity->provider_id, $identity->user->email);

        $this->get('/infravo/oauth/callback/microsoft')->assertRedirect('/infravo/login');
        $this->assertGuest();
        $this->assertFalse($identity->user->hasRole('super_admin'));
    }

    public function test_a_linked_authorized_identity_can_log_in_even_after_an_email_change(): void
    {
        $this->configureProvider();
        $identity = SsoIdentity::factory()->create();
        $identity->user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->mockProviderUser($identity->provider_id, 'changed@example.test');

        $this->get('/infravo/oauth/callback/microsoft')->assertRedirect('/infravo');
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

        $this->get('/infravo/oauth/callback/microsoft')->assertRedirect('/infravo/login');
        $this->assertGuest();
    }

    public function test_invalid_oauth_state_cannot_log_in(): void
    {
        $this->configureProvider();
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->once()->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('microsoft')->once()->andReturn($provider);

        $this->get('/infravo/oauth/callback/microsoft')
            ->assertRedirect('/infravo/login')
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
