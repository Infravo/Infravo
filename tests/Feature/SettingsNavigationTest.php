<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings;
use App\Filament\Pages\SystemUpdates;
use App\Filament\SettingsNavigation;
use App\Models\Role;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use LaBoiteACode\FilamentLogsExplorer\FilamentLogsExplorerPlugin;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SettingsNavigationTest extends TestCase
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

    private function document(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }

    public function test_settings_open_the_first_menu_item_system_updates(): void
    {
        $this->administrator();

        $xpath = $this->document($this->get(Settings::getUrl())->assertOk());

        $this->assertSame(SystemUpdates::getUrl(), $xpath->query('//*[@aria-label="Settings navigation"]//a')->item(0)?->getAttribute('href'));
        $this->assertSame(SystemUpdates::getUrl(), SettingsNavigation::landingUrl());
        $this->get(Settings::getNavigationUrl())->assertOk()->assertSee(__('System updates'));
    }

    public function test_main_navigation_contains_one_settings_entry_instead_of_administration_children(): void
    {
        $this->administrator();

        $response = $this->get('/app')->assertOk();

        $xpath = $this->document($response);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.Settings::getNavigationUrl().'"]')->length);
        foreach (['users', 'departments', 'invoice-routing-rules', 'job-titles', 'device-types', 'shield/roles', 'custom-fields', 'file-manager', 'activitylogs', 'application-logs'] as $path) {
            $this->assertSame(0, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.url('/app/'.$path).'"]')->length, $path);
        }
        $this->assertSame(0, $xpath->query('//*[@aria-label="Settings navigation"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.url('/app/assets').'"]')->length);
    }

    #[DataProvider('administrationPages')]
    public function test_existing_administration_urls_show_the_shared_content_menu_with_the_correct_active_item(string $path, string $activePath): void
    {
        $this->administrator();
        Storage::fake('settings-navigation-logs');
        FilamentLogsExplorerPlugin::get()->logDirectory(Storage::disk('settings-navigation-logs')->path(''));

        $response = $this->get('/app/'.$path)->assertOk();

        $xpath = $this->document($response);
        $navigation = '//*[@aria-label="Settings navigation"]';
        $this->assertSame(1, $xpath->query($navigation)->length);
        $this->assertSame(26, $xpath->query($navigation.'//a')->length);
        $this->assertSame(1, $xpath->query($navigation.'//li[contains(concat(" ", normalize-space(@class), " "), " fi-active ")]//a[@href="'.url('/app/'.$activePath).'"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//li[contains(concat(" ", normalize-space(@class), " "), " fi-active ")]//a[@href="'.Settings::getNavigationUrl().'"]')->length);
    }

    public static function administrationPages(): array
    {
        return [
            ['settings', 'settings'], ['users', 'users'], ['users/create', 'users'],
            ['settings?section=general', 'settings?section=general'],
            ['settings?section=sso', 'settings?section=sso'],
            ['settings?section=entra', 'settings?section=sso'],
            ['settings?section=directory', 'settings?section=sso'],
            ['settings?section=invoices', 'settings?section=invoices'],
            ['settings?section=siem', 'settings?section=siem'], ['audit-logs', 'audit-logs'],
            ['device-types', 'device-types'], ['departments', 'departments'], ['invoice-routing-rules', 'invoice-routing-rules'],
            ['job-titles', 'job-titles'], ['job-titles/create', 'job-titles'],
            ['shield/roles', 'shield/roles'], ['shield/roles/create', 'shield/roles'],
            ['custom-fields', 'custom-fields'], ['file-manager', 'file-manager'],
            ['activitylogs', 'activitylogs'], ['application-logs', 'application-logs'],
        ];
    }

    #[DataProvider('systemSections')]
    public function test_system_sections_render_their_own_form_without_tabs(string $query, string $field, string $activePath): void
    {
        $this->administrator();

        $response = $this->get('/app/settings'.$query)->assertOk();

        $xpath = $this->document($response);
        $this->assertSame(0, $xpath->query('//form//*[@role="tablist"]')->length);
        $this->assertSame(1, $xpath->query('//form//*[@id="form.'.$field.'"]')->length);
        $this->assertSame(1, $xpath->query('//*[@aria-label="Settings navigation"]//a[@aria-current="page" and @href="'.url('/app/'.$activePath).'"]')->length);
        $this->assertSame(1, $xpath->query('//form//*[@id="form.app_name" or @id="form.support_email" or @id="form.invoice_mailbox"]')->length);
    }

    public static function systemSections(): array
    {
        return [
            'default branding' => ['', 'app_name', 'settings'],
            'general' => ['?section=general', 'support_email', 'settings?section=general'],
            'invoices' => ['?section=invoices', 'invoice_mailbox', 'settings?section=invoices'],
            'unknown section' => ['?section=missing', 'app_name', 'settings'],
            'malformed section' => ['?section[]=general', 'app_name', 'settings'],
        ];
    }

    #[DataProvider('ssoTabs')]
    public function test_entra_and_active_directory_share_the_sso_page_as_two_tabs(string $query, int $activeTab): void
    {
        $this->administrator();

        $response = $this->get('/app/settings'.$query)->assertOk()->assertSee('activeTab: '.$activeTab, escape: false);

        $xpath = $this->document($response);
        $this->assertSame(['Entra ID', 'Active Directory'], array_map(fn ($tab): string => trim($tab->textContent), iterator_to_array($xpath->query('//form//*[@role="tablist"]//button'))));
        $this->assertSame(1, $xpath->query('//form//*[@id="form.entra_client_id"]')->length);
        $this->assertSame(1, $xpath->query('//form//*[@id="form.directory_host"]')->length);
        $this->assertSame(1, $xpath->query('//*[@aria-label="Settings navigation"]//a[@aria-current="page" and @href="'.url('/app/settings?section=sso').'"]')->length);
    }

    public static function ssoTabs(): array
    {
        return [
            'sso' => ['?section=sso', 1],
            'entra tab' => ['?section=sso&tab=entra', 1],
            'directory tab' => ['?section=sso&tab=directory', 2],
            'old entra link' => ['?section=entra', 1],
            'old directory link' => ['?section=directory', 2],
        ];
    }

    /** @return list<array{string}> */
    public static function administrationPaths(): array
    {
        return array_map(fn (array $page): array => [$page[0]], self::administrationPages());
    }

    #[DataProvider('administrationPaths')]
    public function test_every_settings_page_has_breadcrumbs_starting_with_settings(string $path): void
    {
        $this->administrator();
        Storage::fake('settings-navigation-logs');
        FilamentLogsExplorerPlugin::get()->logDirectory(Storage::disk('settings-navigation-logs')->path(''));

        $xpath = $this->document($this->get('/app/'.$path)->assertOk());

        $breadcrumbs = $xpath->query('//header[contains(@class,"fi-header")]//*[contains(@class,"fi-breadcrumbs")]//li');
        $this->assertGreaterThanOrEqual(2, $breadcrumbs->length, $path);
        $this->assertSame('Settings', trim($breadcrumbs->item(0)->textContent), $path);
        $this->assertSame(0, $xpath->query('//header[contains(@class,"fi-header")]//*[contains(@class,"fi-header-subheading")]')->length, $path);
    }

    public function test_settings_sections_use_their_own_name_as_heading(): void
    {
        $this->administrator();

        $xpath = $this->document($this->get('/app/settings?section=siem')->assertOk());

        $this->assertSame('SIEM', trim($xpath->query('//h1[contains(@class,"fi-header-heading")]')->item(0)->textContent));
        $this->assertSame(['Settings', 'SIEM'], array_map(fn ($item): string => trim($item->textContent), iterator_to_array($xpath->query('//*[contains(@class,"fi-breadcrumbs")]//li'))));
    }

    public function test_record_editing_keeps_the_settings_context_and_user_actions(): void
    {
        $this->administrator();
        $target = User::factory()->create();

        $response = $this->get('/app/users/'.$target->id.'/edit')->assertOk()->assertSee('Save changes')->assertSee($target->email);

        $xpath = $this->document($response);
        $this->assertSame(1, $xpath->query('//*[@aria-label="Settings navigation"]//li[contains(@class,"fi-active")]//a[@href="'.url('/app/users').'"]')->length);
    }

    #[DataProvider('delegatedReaders')]
    public function test_delegated_readers_keep_their_existing_section_without_receiving_global_settings(string $permission, string $path): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        $this->get('/app/settings')->assertRedirect(url('/app/'.$path));
        $response = $this->get('/app/'.$path)->assertOk()->assertDontSee('Replace client secret');

        $xpath = $this->document($response);
        $this->assertSame(1, $xpath->query('//*[@aria-label="Settings navigation"]//a')->length);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.url('/app/'.$path).'"]')->length);
        $this->get('/app/users')->assertForbidden();
        $this->assertDatabaseCount('application_settings', 0);
    }

    public static function delegatedReaders(): array
    {
        return [['ViewAny:Activity', 'activitylogs'], ['ViewAny:Role', 'shield/roles']];
    }

    public function test_users_without_administration_permissions_do_not_see_the_settings_entry(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);

        $response = $this->get('/app')->assertOk();

        $xpath = $this->document($response);
        $this->assertSame(0, $xpath->query('//*[@id="fi-main-sidebar"]//a[contains(@href,"/settings")]')->length);
        $this->get('/app/settings')->assertForbidden();
    }

    #[DataProvider('configurationActions')]
    public function test_a_delegated_reader_cannot_execute_configuration_actions(string $action): void
    {
        $user = $this->administrator();
        $component = Livewire::test(Settings::class);
        $user->removeRole('super_admin');
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('ViewAny:Activity', 'web'));

        $component->call($action)->assertForbidden();

        $this->assertDatabaseCount('application_settings', 0);
    }

    public static function configurationActions(): array
    {
        return [['save'], ['testEntra'], ['testDirectory'], ['testInvoiceMailbox'], ['testInvoiceOcr']];
    }
}
