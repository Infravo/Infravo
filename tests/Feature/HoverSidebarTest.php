<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HoverSidebarTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_sidebar_loads_hover_assets_and_all_authorized_navigation_once(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $response = $this->actingAs($user)->get('/infravo');

        $response->assertOk()
            ->assertSee('/css/vitisstudio/filament-hover-sidebar/filament-hover-sidebar.css', false)
            ->assertSee('/js/vitisstudio/filament-hover-sidebar/filament-hover-sidebar.js', false)
            ->assertSee('window.fhsConfig', false)
            ->assertSee('Open menu and keep it open')->assertSee('Close menu')
            ->assertDontSee('drilldown-sidebar')->assertDontSee('fi-dd-');
        $sidebar = $this->sidebar($response->getContent());
        $this->assertSame([
            '/infravo', '/infravo/calendar', '/infravo/procurement-requests', '/infravo/suppliers', '/infravo/assets', '/infravo/contracts',
            '/infravo/device-handovers', '/infravo/document-approvals', '/infravo/tasks', '/infravo/external-service-providers', '/infravo/support-tickets',
            '/infravo/subnets', '/infravo/ip-addresses', '/infravo/software-products', '/infravo/software-advisory-matches', '/infravo/vulnerabilities',
            '/infravo/invoice-inbox-items', '/infravo/budgets', '/infravo/budget-lines', '/infravo/budget-expenses',
            '/infravo/workflow-runs', '/infravo/workflows', '/infravo/workflow-secrets', '/infravo/intune-scripts',
            '/infravo/settings',
        ], $this->linkPaths($sidebar));
        $administration = $sidebar->query('//*[@id="fi-main-sidebar"]//li[@data-group-label="Administration"]')->item(0);
        $this->assertNotNull($administration);
        $this->assertStringContainsString('fi-collapsible', $administration->getAttribute('class'));
    }

    public function test_baseline_panel_user_sees_dashboard_and_no_forbidden_menu_items(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $response = $this->actingAs($user)->get('/infravo');

        $response->assertOk();
        $this->assertSame(['/infravo'], $this->linkPaths($this->sidebar($response->getContent())));
    }

    public function test_panel_brand_renders_separate_accessible_menu_button_and_dashboard_link(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $response = $this->actingAs($user)->get('/infravo');

        $response->assertOk();
        $document = $this->sidebar($response->getContent());
        $brand = $document->query('//*[@id="fi-main-sidebar"]//*[contains(concat(" ", normalize-space(@class), " "), " ifv-brand ")]');
        $this->assertSame(1, $brand->length);

        $buttons = $document->query('.//button', $brand->item(0));
        $this->assertSame(1, $buttons->length);
        $button = $buttons->item(0);
        $this->assertSame('button', $button->getAttribute('type'));
        $this->assertSame('Open menu', $button->getAttribute('aria-label'));
        $this->assertSame('fi-main-sidebar', $button->getAttribute('aria-controls'));
        $this->assertSame(0, $document->query('ancestor::a', $button)->length);

        $links = $document->query('.//a', $brand->item(0));
        $this->assertSame(1, $links->length);
        $link = $links->item(0);
        $this->assertSame('/infravo', parse_url($link->getAttribute('href'), PHP_URL_PATH));
        $this->assertSame('Infravo – Dashboard', $link->getAttribute('aria-label'));
        $this->assertSame(0, $document->query('ancestor::button', $link)->length);
        $this->assertSame(0, $document->query('.//img[not(@alt="")]', $brand->item(0))->length);
    }

    #[DataProvider('singleResourcePermissions')]
    public function test_sidebar_contains_only_the_resources_allowed_by_shield(string $permission, string $path): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        $response = $this->actingAs($user)->get('/infravo');

        $response->assertOk()->assertSee('IP Address Management');
        $this->assertSame(['/infravo', $path], $this->linkPaths($this->sidebar($response->getContent())));
    }

    public static function singleResourcePermissions(): array
    {
        return [['ViewAny:Subnet', '/infravo/subnets'], ['ViewAny:IpAddress', '/infravo/ip-addresses']];
    }

    public function test_audit_reader_retains_collapsible_administration_without_role_or_ip_links(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('ViewAny:Activity', 'web'));

        $response = $this->actingAs($user)->get('/infravo');

        $response->assertOk();
        $this->assertSame(['/infravo', '/infravo/activitylogs'], $this->linkPaths($this->sidebar($response->getContent())));
    }

    #[DataProvider('activeResourcePaths')]
    public function test_active_resource_link_retains_aria_current_in_the_hover_sidebar(string $path): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $response = $this->actingAs($user)->get($path);

        $response->assertOk();
        $sidebar = $this->sidebar($response->getContent());
        $activeLinks = $sidebar->query('//*[@id="fi-main-sidebar"]//a[@aria-current="page"]');
        $this->assertSame(1, $activeLinks->length);
        $this->assertSame($path, parse_url($activeLinks->item(0)->getAttribute('href'), PHP_URL_PATH));
    }

    public static function activeResourcePaths(): array
    {
        return [['/infravo/assets'], ['/infravo/subnets'], ['/infravo/ip-addresses'], ['/infravo/calendar']];
    }

    private function sidebar(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]')->length);

        return $xpath;
    }

    /** @return list<string> */
    private function linkPaths(DOMXPath $sidebar): array
    {
        $paths = [];
        foreach ($sidebar->query('//*[@id="fi-main-sidebar"]//nav//a[@href]') as $link) {
            $path = parse_url($link->getAttribute('href'), PHP_URL_PATH);
            if ($path !== '/infravo/profile') {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
