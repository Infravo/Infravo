<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\SupportPermissionsSeeder;
use DutchCodingCompany\FilamentSocialite\Http\Middleware\PanelFromUrlQuery;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as OAuthUser;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportPanelAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_support_has_own_login_and_no_public_registration_or_admin_navigation(): void
    {
        $this->get('/support/login')->assertOk()->assertSee('Infravo Support')->assertDontSee('Microsoft Entra ID');
        $this->get('/support/tickets')->assertRedirect('/support/login');
        $this->get('/support/register')->assertNotFound();
        $this->get('/support/oauth/microsoft')->assertNotFound();
        $this->seed(SupportPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('support_user');

        $this->actingAs($user)->get('/support/tickets')->assertOk()->assertSee('My Tickets')
            ->assertDontSee('/infravo/assets', false)->assertDontSee('/infravo/shield/roles', false);
    }

    #[DataProvider('panelRoles')]
    public function test_panel_roles_are_separate(string $role, bool $support, bool $admin): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        $this->assertSame($support, $user->canAccessPanel(Filament::getPanel('support')));
        $this->assertSame($admin, $user->canAccessPanel(Filament::getPanel('infravo')));
    }

    public static function panelRoles(): array
    {
        return ['employee' => ['support_user', true, false], 'agent' => ['support_agent', false, true], 'existing admin user' => ['panel_user', false, true], 'administrator' => ['super_admin', true, true], 'approver' => ['support_approver', true, false]];
    }

    #[DataProvider('loginDestinations')]
    public function test_local_support_login_accepts_only_destinations_within_support(string $intended, string $expected): void
    {
        $this->seed(SupportPermissionsSeeder::class);
        $password = Str::random(24);
        $user = User::factory()->create(['password' => $password]);
        $user->assignRole('support_user');
        $this->withSession(['url.intended' => $intended]);
        Filament::setCurrentPanel(Filament::getPanel('support'));

        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => $password])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect($expected);

        $this->assertAuthenticatedAs($user);
    }

    public static function loginDestinations(): array
    {
        return [
            'own deep link' => ['/support/tickets/1', '/support/tickets/1'],
            'admin page' => ['/infravo/shield/roles', '/support'],
            'external' => ['https://example.test/support/tickets', '/support'],
            'protocol relative' => ['//example.test/support/tickets', '/support'],
            'similar prefix' => ['/support-other', '/support'],
            'dot traversal' => ['/support/../infravo', '/support'],
            'encoded traversal' => ['/support/%2e%2e/infravo', '/support'],
        ];
    }

    public function test_admin_account_without_support_role_cannot_log_in_to_support(): void
    {
        $password = Str::random(24);
        $user = User::factory()->create(['password' => $password]);
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        Filament::setCurrentPanel(Filament::getPanel('support'));

        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => $password])->call('authenticate')->assertHasFormErrors(['email']);

        $this->assertGuest();
    }

    #[DataProvider('supportCallbacks')]
    public function test_linked_employee_can_complete_sso_through_support_or_existing_shared_callback(string $callback): void
    {
        $this->configureProvider();
        $this->seed(SupportPermissionsSeeder::class);
        $identity = SsoIdentity::factory()->create();
        $identity->user->assignRole('support_user');
        $ticket = SupportTicket::factory()->for($identity->user, 'requester')->create();
        $this->mockProviderUser($identity->provider_id, 'changed@example.test');
        $state = PanelFromUrlQuery::encrypt('support');

        $this->withSession(['state' => $state, 'url.intended' => '/support/tickets/'.$ticket->id])
            ->get($callback.'?state='.urlencode($state))->assertRedirect('/support/tickets/'.$ticket->id);

        $this->assertAuthenticatedAs($identity->user);
        $this->get('/infravo/support-tickets')->assertForbidden();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('socialite_users', 1);
    }

    public static function supportCallbacks(): array
    {
        return ['support' => ['/support/oauth/callback/microsoft'], 'registered Entra redirect' => ['/infravo/oauth/callback/microsoft']];
    }

    public function test_linked_approver_sso_opens_the_approval_area_without_admin_access(): void
    {
        $this->configureProvider();
        $this->seed(SupportPermissionsSeeder::class);
        $identity = SsoIdentity::factory()->create();
        $identity->user->assignRole('support_approver');
        $this->mockProviderUser($identity->provider_id, $identity->user->email);
        $state = PanelFromUrlQuery::encrypt('support');

        $this->withSession(['state' => $state])->get('/infravo/oauth/callback/microsoft?state='.urlencode($state))->assertRedirect('/support');
        $this->get('/support')->assertRedirect('/support/approvals');
        $this->get('/support/approvals')->assertOk()->assertSee('Hardware Approvals')->assertDontSee('/support/tickets/create', false);
        $this->get('/infravo/support-tickets')->assertForbidden();
        $this->assertAuthenticatedAs($identity->user);
    }

    public function test_support_sso_rejects_unlinked_email_matches_and_does_not_register_accounts(): void
    {
        $this->configureProvider();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('support_user', 'web'));
        $this->mockProviderUser(Str::uuid()->toString(), $user->email);

        $this->get('/support/oauth/callback/microsoft')->assertRedirect('/support/login');

        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('socialite_users', 0);
    }

    public function test_support_sso_does_not_accept_an_identity_without_support_role(): void
    {
        $this->configureProvider();
        $identity = SsoIdentity::factory()->create();
        $identity->user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->mockProviderUser($identity->provider_id, $identity->user->email);

        $this->get('/support/oauth/callback/microsoft')->assertRedirect('/support/login');

        $this->assertGuest();
    }

    public function test_support_employee_cannot_use_admin_sso_callback_to_gain_admin_access(): void
    {
        $this->configureProvider();
        $identity = SsoIdentity::factory()->create();
        $identity->user->assignRole(Role::findOrCreate('support_user', 'web'));
        $this->mockProviderUser($identity->provider_id, $identity->user->email);

        $this->get('/infravo/oauth/callback/microsoft')->assertRedirect('/infravo/login');

        $this->assertGuest();
        $this->assertFalse($identity->user->hasRole('panel_user'));
    }

    public function test_invalid_state_fails_sso_in_support_without_authenticating(): void
    {
        $this->configureProvider();
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->once()->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('microsoft')->once()->andReturn($provider);

        $this->withSession(['state' => 'expected'])->get('/support/oauth/callback/microsoft?state=forged')
            ->assertRedirect('/support/login')->assertSessionHas('filament-socialite-login-error');

        $this->assertGuest();
    }

    private function configureProvider(): void
    {
        config(['services.microsoft' => [
            'enabled' => true, 'tenant' => '11111111-1111-1111-1111-111111111111',
            'client_id' => Str::uuid()->toString(), 'client_secret' => Str::random(32),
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
}
