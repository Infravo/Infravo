<?php

namespace Tests\Feature;

use App\ActiveDirectoryConnection;
use App\ApplicationSettings;
use App\EntraConnection;
use App\Filament\Pages\Settings;
use App\Models\ApplicationSetting;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ApplicationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    /** @return array<string, mixed> */
    private function entraData(): array
    {
        return ['entra_enabled' => true, 'entra_tenant_id' => '11111111-1111-4111-8111-111111111111',
            'entra_client_id' => '22222222-2222-4222-8222-222222222222', 'entra_client_secret' => 'synthetic-client-secret'];
    }

    /** @return array<string, mixed> */
    private function directoryData(): array
    {
        return ['directory_enabled' => true, 'directory_host' => 'dc.example.test', 'directory_port' => 636,
            'directory_security' => 'ldaps', 'directory_base_dn' => 'DC=example,DC=test',
            'directory_bind_dn' => 'svc@example.test', 'directory_password' => 'synthetic-bind-password'];
    }

    public function test_the_sign_out_after_inactivity_overrides_the_server_default_on_the_next_request(): void
    {
        $admin = $this->administrator();
        $default = config('session.lifetime');
        $this->get('/app/login');
        $this->assertSame($default, config('session.lifetime'));

        Livewire::withQueryParams(['section' => 'general'])->test(Settings::class)->fillForm(['session_lifetime_minutes' => 10080])->call('save')->assertHasNoFormErrors();
        auth()->logout();
        $response = $this->get('/app/login')->assertOk();

        $this->assertSame(10080, config('session.lifetime'));
        $cookie = collect($response->headers->getCookies())->first(fn ($cookie): bool => $cookie->getName() === config('session.cookie'));
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $cookie->getExpiresTime(), 5);
        $this->expectException(ValidationException::class);
        app(ApplicationSettings::class)->save($admin, ['session_lifetime_minutes' => 999], 1);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/app/settings')->assertRedirect('/app/login');
    }

    #[DataProvider('nonAdministrators')]
    public function test_other_roles_cannot_read_or_modify_global_settings(string $role): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));
        $this->actingAs($user);

        $this->get('/app/settings')->assertForbidden();
        $this->assertFalse(Settings::canAccess());
        $this->assertDatabaseCount('application_settings', 0);
    }

    public static function nonAdministrators(): array
    {
        return array_map(fn (string $role): array => [$role], ['panel_user', 'support_agent', 'procurement_it', 'document_reviewer', 'document_approver']);
    }

    public function test_administrator_can_save_the_native_settings_form(): void
    {
        $this->administrator();
        $this->get('/app/settings')->assertOk()->assertSee('Branding')->assertSee('SSO');

        Livewire::test(Settings::class)->fillForm(['app_name' => 'Firmenportal'])
            ->call('save')->assertHasNoFormErrors()->assertRedirect(Settings::getUrl());

        $record = ApplicationSetting::sole();
        $this->assertSame('Firmenportal', $record->values['app_name']);
        $this->assertSame(14, $record->values['offer_validity_days']);
        $this->assertSame(1, $record->revision);
    }

    public function test_saving_a_system_section_preserves_the_other_sections_and_stored_secrets(): void
    {
        $admin = $this->administrator();
        app(ApplicationSettings::class)->save($admin, [...$this->entraData(), ...$this->directoryData(), 'app_name' => 'Firmenportal'], 0);

        Livewire::withQueryParams(['section' => 'general'])->test(Settings::class)
            ->fillForm(['offer_validity_days' => 21])
            ->set('data.app_name', 'Ungewollter Name')->set('data.entra_enabled', false)
            ->set('data.entra_client_secret', 'unwanted-secret')->call('save')
            ->assertHasNoFormErrors()->assertRedirect(Settings::getUrl(['section' => 'general']));

        $record = ApplicationSetting::sole();
        $this->assertSame(21, $record->values['offer_validity_days']);
        $this->assertSame('Firmenportal', $record->values['app_name']);
        $this->assertTrue($record->values['entra_enabled']);
        $this->assertTrue($record->values['directory_enabled']);
        $this->assertSame('synthetic-client-secret', $record->secrets['entra_client_secret']);
        $this->assertSame('synthetic-bind-password', $record->secrets['directory_password']);
        $this->assertSame(2, $record->revision);
        $this->assertSame(['offer_validity_days'], Activity::where('log_name', 'settings')->latest('id')->first()->properties['changed_fields']);
    }

    public function test_entra_settings_can_be_saved_from_the_sso_page(): void
    {
        $this->administrator();
        Role::findOrCreate('panel_user', 'web');

        Livewire::withQueryParams(['section' => 'sso'])->test(Settings::class)
            ->assertFormFieldHidden('entra_new_user_role')
            ->fillForm([...$this->entraData(), 'entra_create_users' => true, 'entra_new_user_role' => 'panel_user', 'entra_button_label' => 'Mit Firmenkonto anmelden'])
            ->assertFormFieldVisible('entra_new_user_role')
            ->call('save')->assertHasNoFormErrors()->assertRedirect(Settings::getUrl(['section' => 'sso', 'tab' => 'entra']));

        $record = ApplicationSetting::sole();
        $this->assertTrue($record->values['entra_enabled']);
        $this->assertTrue($record->values['entra_create_users']);
        $this->assertSame('panel_user', $record->values['entra_new_user_role']);
        $this->assertSame('Mit Firmenkonto anmelden', $record->values['entra_button_label']);
        $this->assertSame(['create_users' => true, 'new_user_role' => 'panel_user'], array_intersect_key(app(ApplicationSettings::class)->entra(), ['create_users' => 0, 'new_user_role' => 0]));
        $this->assertSame('11111111-1111-4111-8111-111111111111', $record->values['entra_tenant_id']);
        $this->assertSame('22222222-2222-4222-8222-222222222222', $record->values['entra_client_id']);
        $this->assertSame('synthetic-client-secret', $record->secrets['entra_client_secret']);
    }

    public function test_directory_settings_can_be_saved_from_the_sso_page_and_keep_their_tab_open(): void
    {
        $this->administrator();

        Livewire::withQueryParams(['section' => 'sso', 'tab' => 'directory'])->test(Settings::class)->fillForm($this->directoryData())
            ->call('save')->assertHasNoFormErrors()->assertRedirect(Settings::getUrl(['section' => 'sso', 'tab' => 'directory']));

        $record = ApplicationSetting::sole();
        $this->assertTrue($record->values['directory_enabled']);
        $this->assertSame('dc.example.test', $record->values['directory_host']);
        $this->assertSame('DC=example,DC=test', $record->values['directory_base_dn']);
        $this->assertSame('svc@example.test', $record->values['directory_bind_dn']);
        $this->assertSame('synthetic-bind-password', $record->secrets['directory_password']);
    }

    public function test_branding_is_used_by_both_login_pages_and_only_current_images_are_public(): void
    {
        Storage::fake('branding');
        $admin = $this->administrator();
        $settings = app(ApplicationSettings::class);
        $settings->save($admin, ['app_name' => 'Firmenportal', 'logo_light' => UploadedFile::fake()->image('logo.png'),
            'favicon' => UploadedFile::fake()->image('icon.png')], 0);
        $filename = $settings->values()['logo_light'];
        auth()->logout();

        $this->get('/app/login')->assertOk()->assertSee('Firmenportal')->assertSee('/branding/'.$filename, false);
        $this->get('/support/login')->assertOk()->assertSee('Firmenportal Support')->assertSee('/branding/'.$filename, false);
        $this->get(route('branding.image', ['filename' => $filename]))->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/branding/11111111-1111-4111-8111-111111111111.png')->assertNotFound();
        $settings->save($admin, ['remove_logo_light' => true], 1);
        $this->get(route('branding.image', ['filename' => $filename]))->assertNotFound();
        Storage::disk('branding')->assertExists($filename);
    }

    public function test_secrets_are_encrypted_and_never_prefilled_or_written_to_audit_data(): void
    {
        $admin = $this->administrator();
        $settings = app(ApplicationSettings::class);
        $settings->save($admin, [...$this->entraData(), ...$this->directoryData()], 0);

        $raw = DB::table('application_settings')->value('secrets');
        $this->assertStringNotContainsString('synthetic-client-secret', $raw);
        $this->assertStringNotContainsString('synthetic-bind-password', $raw);
        $this->assertArrayNotHasKey('secrets', ApplicationSetting::sole()->toArray());
        Livewire::test(Settings::class)->assertSet('data.entra_client_secret', null)->assertSet('data.directory_password', null)
            ->assertDontSee('synthetic-client-secret')->assertDontSee('synthetic-bind-password');
        $this->get('/app/settings')->assertOk()->assertDontSee('synthetic-client-secret')->assertDontSee('synthetic-bind-password');
        $this->assertStringNotContainsString('synthetic-client-secret', Activity::where('log_name', 'settings')->get()->toJson());
        $this->assertStringNotContainsString('synthetic-bind-password', Activity::where('log_name', 'settings')->get()->toJson());
    }

    public function test_blank_secret_inputs_preserve_values_and_explicit_clear_overrides_environment_fallback(): void
    {
        $admin = $this->administrator();
        config(['services.microsoft.client_secret' => 'environment-secret']);
        $settings = app(ApplicationSettings::class);
        $settings->save($admin, $this->entraData(), 0);
        $settings->save($admin, ['app_name' => 'Neuer Name', 'entra_client_secret' => ''], 1);

        $this->assertSame('synthetic-client-secret', $settings->secret('entra_client_secret'));
        $settings->save($admin, ['entra_enabled' => false, 'clear_entra_secret' => true], 2);
        $settings->apply();
        $this->assertNull($settings->secret('entra_client_secret'));
        $this->assertNull(config('services.microsoft.client_secret'));
        $this->assertFalse(config('services.microsoft.enabled'));
    }

    public function test_enabling_entra_changes_the_existing_sso_buttons_without_provisioning_users(): void
    {
        $admin = $this->administrator();
        $settings = app(ApplicationSettings::class);
        $settings->save($admin, $this->entraData(), 0);
        auth()->logout();

        $this->get('/app/login')->assertOk()->assertSee('Sign in with Microsoft');
        $this->get('/support/login')->assertOk()->assertSee('Sign in with Microsoft');
        $this->assertSame('11111111-1111-4111-8111-111111111111', config('services.microsoft.tenant'));
        $this->assertDatabaseCount('socialite_users', 0);
        $this->assertDatabaseCount('users', 1);
        $settings->save($admin, ['entra_enabled' => false], 1);
        $this->get('/app/login')->assertOk()->assertDontSee('Sign in with Microsoft');
        $this->get('/app/oauth/microsoft')->assertNotFound();
    }

    public function test_stale_edit_cannot_overwrite_newer_settings(): void
    {
        $admin = $this->administrator();
        $page = Livewire::test(Settings::class);
        app(ApplicationSettings::class)->save($admin, ['app_name' => 'Aktueller Stand'], 0);

        $page->fillForm(['app_name' => 'Veralteter Stand'])->call('save')->assertHasErrors('settings');

        $this->assertSame('Aktueller Stand', ApplicationSetting::sole()->values['app_name']);
    }

    public function test_revoked_administrator_cannot_save_or_test_a_connection_from_an_open_page(): void
    {
        $admin = $this->administrator();
        $page = Livewire::test(Settings::class);
        $admin->removeRole('super_admin');
        $this->mock(EntraConnection::class)->shouldNotReceive('test');

        $page->call('testEntra')->assertForbidden();
        $this->assertDatabaseCount('application_settings', 0);
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_settings_do_not_partially_save(array $data, string $field): void
    {
        $admin = $this->administrator();
        try {
            app(ApplicationSettings::class)->save($admin, $data, 0);
            $this->fail('Invalid settings were accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
        $this->assertDatabaseCount('application_settings', 0);
    }

    public static function invalidSettings(): array
    {
        return [
            'name required' => [['app_name' => ''], 'app_name'],
            'name control characters' => [['app_name' => "Portal\r\nHeader"], 'app_name'],
            'offer range' => [['offer_validity_days' => 0], 'offer_validity_days'],
            'entra tenant' => [['entra_enabled' => true, 'entra_tenant_id' => 'common'], 'entra_tenant_id'],
            'super admin for new SSO users' => [['entra_create_users' => true, 'entra_new_user_role' => 'super_admin'], 'entra_new_user_role'],
            'ad host URI' => [['directory_host' => 'ldap://dc.example.test/'], 'directory_host'],
            'unencrypted LDAP' => [['directory_security' => 'none'], 'directory_security'],
            'port range' => [['directory_port' => 70000], 'directory_port'],
        ];
    }

    public function test_active_connectors_require_secrets_and_cannot_clear_them_while_enabled(): void
    {
        $admin = $this->administrator();
        $settings = app(ApplicationSettings::class);
        $settings->save($admin, $this->directoryData(), 0);
        try {
            $settings->save($admin, ['clear_directory_password' => true], 1);
            $this->fail('Aktive Zugangsdaten wurden entfernt.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('directory_password', $exception->errors());
        }
        $this->assertSame('synthetic-bind-password', $settings->secret('directory_password'));
        $this->assertSame(1, ApplicationSetting::sole()->revision);
    }

    public function test_unknown_keys_cannot_change_mail_transport_callback_or_authorization(): void
    {
        $admin = $this->administrator();
        $settings = app(ApplicationSettings::class);
        $settings->save($admin, ['app_name' => 'Portal', 'mail' => ['default' => 'smtp'], 'entra_redirect_uri' => 'https://untrusted.example/callback', 'role' => 'admin', 'id' => 5], 0);

        $values = ApplicationSetting::sole()->values;
        $this->assertArrayNotHasKey('mail', $values);
        $this->assertArrayNotHasKey('role', $values);
        $this->assertNotSame('https://untrusted.example/callback', $values['entra_redirect_uri']);
        $this->assertSame(1, ApplicationSetting::sole()->id);
        $this->assertSame('array', config('mail.default'));
    }

    public function test_svg_cannot_be_uploaded_or_published_as_a_logo(): void
    {
        Storage::fake('branding');
        $admin = $this->administrator();
        $file = UploadedFile::fake()->createWithContent('unsafe.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');
        try {
            app(ApplicationSettings::class)->save($admin, ['logo_light' => $file], 0);
            $this->fail('Executable SVG was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('logo_light', $exception->errors());
        }
        $this->assertSame([], Storage::disk('branding')->allFiles());
        $this->assertDatabaseCount('application_settings', 0);
    }

    public function test_mails_escape_the_custom_brand_and_display_the_support_contact(): void
    {
        $admin = $this->administrator();
        app(ApplicationSettings::class)->save($admin, ['app_name' => '<script>Portal</script>', 'organization_name' => 'Beispiel & Partner', 'support_email' => 'help@example.test'], 0);

        $html = (new MailMessage)->line('Nachricht')->render();

        $this->assertStringContainsString('&lt;script&gt;Portal&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>Portal</script>', $html);
        $this->assertStringContainsString('help@example.test', $html);
        $this->assertStringContainsString('Beispiel &amp; Partner', $html);
    }

    public function test_saved_deadline_defaults_are_applied_by_scheduled_commands(): void
    {
        $admin = $this->administrator();
        app(ApplicationSettings::class)->save($admin, ['offer_validity_days' => 21, 'document_reminder_days' => 4, 'procurement_reminder_days' => 7], 0);

        $this->artisan('documents:remind')->assertSuccessful();
        $this->artisan('procurement:remind')->assertSuccessful();

        $this->assertSame(21, config('documents.offer_validity_days'));
        $this->assertSame(4, config('documents.first_reminder_business_days'));
        $this->assertSame(7, config('procurement.approval_reminder_days'));
    }

    public function test_background_mail_uses_the_current_brand_as_sender_without_an_http_request(): void
    {
        $admin = $this->administrator();
        app(ApplicationSettings::class)->save($admin, ['app_name' => 'Firmenportal'], 0);

        $sent = Mail::raw('Testnachricht', fn ($message) => $message->to('recipient@example.test'));

        $this->assertSame('Firmenportal', $sent->getOriginalMessage()->getFrom()[0]->getName());
    }

    public function test_entra_test_only_contacts_the_expected_tenant_discovery_endpoint(): void
    {
        Http::preventStrayRequests();
        $issuer = 'https://login.microsoftonline.com/11111111-1111-4111-8111-111111111111/v2.0';
        Http::fake([$issuer.'/.well-known/openid-configuration' => Http::response(['issuer' => $issuer])]);

        $result = app(EntraConnection::class)->test('11111111-1111-4111-8111-111111111111');

        $this->assertStringContainsString('Entra tenant reachable', $result);
        Http::assertSentCount(1);
    }

    public function test_entra_test_rejects_an_unexpected_issuer(): void
    {
        Http::preventStrayRequests();
        $url = 'https://login.microsoftonline.com/11111111-1111-4111-8111-111111111111/v2.0/.well-known/openid-configuration';
        Http::fake([$url => Http::response(['issuer' => 'https://untrusted.example'])]);
        try {
            app(EntraConnection::class)->test('11111111-1111-4111-8111-111111111111');
            $this->fail('Wrong issuer was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('entra', $exception->errors());
        }
        Http::assertSentCount(1);
    }

    public function test_ad_page_uses_saved_configuration_without_returning_the_password(): void
    {
        $admin = $this->administrator();
        app(ApplicationSettings::class)->save($admin, $this->directoryData(), 0);
        $this->mock(ActiveDirectoryConnection::class)->shouldReceive('test')->once()->with([
            'enabled' => true, 'host' => 'dc.example.test', 'port' => 636, 'security' => 'ldaps',
            'base_dn' => 'DC=example,DC=test', 'bind_dn' => 'svc@example.test', 'password' => 'synthetic-bind-password',
        ])->andReturn('Connection confirmed.');

        Livewire::test(Settings::class)->call('testDirectory')->assertNotified('Connection test')
            ->assertSet('data.directory_password', null)->assertDontSee('synthetic-bind-password');
    }
}
