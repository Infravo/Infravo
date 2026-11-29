<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings;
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

    public function test_main_navigation_contains_one_settings_entry_instead_of_administration_children(): void
    {
        $this->administrator();

        $response = $this->get('/infravo')->assertOk();

        $xpath = $this->document($response);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.Settings::getUrl().'"]')->length);
        foreach (['users', 'departments', 'invoice-routing-rules', 'job-titles', 'device-types', 'shield/roles', 'custom-fields', 'file-manager', 'activitylogs', 'application-logs'] as $path) {
            $this->assertSame(0, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.url('/infravo/'.$path).'"]')->length, $path);
        }
        $this->assertSame(0, $xpath->query('//*[@aria-label="Settings navigation"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.url('/infravo/assets').'"]')->length);
    }

    #[DataProvider('administrationPages')]
    public function test_existing_administration_urls_show_the_shared_content_menu_with_the_correct_active_item(string $path, string $activePath): void
    {
        $this->administrator();
        Storage::fake('settings-navigation-logs');
        FilamentLogsExplorerPlugin::get()->logDirectory(Storage::disk('settings-navigation-logs')->path(''));

        $response = $this->get('/infravo/'.$path)->assertOk();

        $xpath = $this->document($response);
        $navigation = '//*[@aria-label="Settings navigation"]';
        $this->assertSame(1, $xpath->query($navigation)->length);
        $this->assertSame(26, $xpath->query($navigation.'//a')->length);
        $this->assertSame(1, $xpath->query($navigation.'//li[contains(concat(" ", normalize-space(@class), " "), " fi-active ")]//a[@href="'.url('/infravo/'.$activePath).'"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//li[contains(concat(" ", normalize-space(@class), " "), " fi-active ")]//a[@href="'.Settings::getUrl().'"]')->length);
    }

    public static function administrationPages(): array
    {
        return [
            ['settings', 'settings'], ['users', 'users'], ['users/create', 'users'],
            ['settings?section=general', 'settings?section=general'],
            ['settings?section=entra', 'settings?section=entra'],
            ['settings?section=directory', 'settings?section=directory'],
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

        $response = $this->get('/infravo/settings'.$query)->assertOk();

        $xpath = $this->document($response);
        $this->assertSame(0, $xpath->query('//form//*[@role="tablist"]')->length);
        $this->assertSame(1, $xpath->query('//form//*[@id="form.'.$field.'"]')->length);
        $this->assertSame(1, $xpath->query('//*[@aria-label="Settings navigation"]//a[@aria-current="page" and @href="'.url('/infravo/'.$activePath).'"]')->length);
        $this->assertSame(1, $xpath->query('//form//*[@id="form.app_name" or @id="form.support_email" or @id="form.entra_client_id" or @id="form.directory_host" or @id="form.invoice_mailbox"]')->length);
    }

    public static function systemSections(): array
    {
        return [
            'default branding' => ['', 'app_name', 'settings'],
            'general' => ['?section=general', 'support_email', 'settings?section=general'],
            'entra' => ['?section=entra', 'entra_client_id', 'settings?section=entra'],
            'directory' => ['?section=directory', 'directory_host', 'settings?section=directory'],
            'invoices' => ['?section=invoices', 'invoice_mailbox', 'settings?section=invoices'],
            'unknown section' => ['?section=missing', 'app_name', 'settings'],
            'malformed section' => ['?section[]=general', 'app_name', 'settings'],
        ];
    }

    public function test_record_editing_keeps_the_settings_context_and_user_actions(): void
    {
        $this->administrator();
        $target = User::factory()->create();

        $response = $this->get('/infravo/users/'.$target->id.'/edit')->assertOk()->assertSee('Save changes')->assertSee($target->email);

        $xpath = $this->document($response);
        $this->assertSame(1, $xpath->query('//*[@aria-label="Settings navigation"]//li[contains(@class,"fi-active")]//a[@href="'.url('/infravo/users').'"]')->length);
    }

    #[DataProvider('delegatedReaders')]
    public function test_delegated_readers_keep_their_existing_section_without_receiving_global_settings(string $permission, string $path): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        $this->get('/infravo/settings')->assertRedirect(url('/infravo/'.$path));
        $response = $this->get('/infravo/'.$path)->assertOk()->assertDontSee('Replace client secret');

        $xpath = $this->document($response);
        $this->assertSame(1, $xpath->query('//*[@aria-label="Settings navigation"]//a')->length);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//a[@href="'.url('/infravo/'.$path).'"]')->length);
        $this->get('/infravo/users')->assertForbidden();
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

        $response = $this->get('/infravo')->assertOk();

        $xpath = $this->document($response);
        $this->assertSame(0, $xpath->query('//*[@id="fi-main-sidebar"]//a[contains(@href,"/settings")]')->length);
        $this->get('/infravo/settings')->assertForbidden();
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
