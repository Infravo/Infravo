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

class SidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_sidebar_collapses_to_an_icon_bar_without_hover_expansion_and_lists_authorized_navigation_once(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $response = $this->actingAs($user)->get('/app');

        $response->assertOk()
            ->assertSee('fi-body-has-sidebar-collapsible-on-desktop', false)
            ->assertDontSee('window.fhsConfig', false)->assertDontSee('classList.add("fhs")', false)
            ->assertSee('Expand menu')->assertSee('Collapse menu')
            ->assertDontSee('drilldown-sidebar')->assertDontSee('fi-dd-');
        $sidebar = $this->sidebar($response->getContent());
        $this->assertSame([
            '/app', '/app/calendar', '/app/procurement-requests', '/app/suppliers', '/app/assets', '/app/contracts',
            '/app/device-handovers', '/app/document-approvals', '/app/tasks', '/app/external-service-providers', '/app/support-tickets',
            '/app/subnets', '/app/ip-addresses', '/app/software-products', '/app/software-advisory-matches', '/app/vulnerabilities',
            '/app/invoice-inbox-items', '/app/budgets', '/app/budget-lines', '/app/budget-expenses',
            '/app/workflow-runs', '/app/workflows', '/app/workflow-secrets', '/app/intune-scripts',
            '/app/system-updates',
        ], $this->linkPaths($sidebar));
        $administration = $sidebar->query('//*[@id="fi-main-sidebar"]//li[@data-group-label="Administration"]')->item(0);
        $this->assertNotNull($administration);
        $this->assertStringContainsString('fi-collapsible', $administration->getAttribute('class'));
    }

    public function test_baseline_panel_user_sees_dashboard_and_no_forbidden_menu_items(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $response = $this->actingAs($user)->get('/app');

        $response->assertOk();
        $this->assertSame(['/app'], $this->linkPaths($this->sidebar($response->getContent())));
    }

    public function test_the_whole_panel_brand_is_one_accessible_menu_button(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $response = $this->actingAs($user)->get('/app');

        $response->assertOk();
        $document = $this->sidebar($response->getContent());
        $brand = $document->query('//*[@id="fi-main-sidebar"]//*[contains(concat(" ", normalize-space(@class), " "), " ifv-brand ")]');
        $this->assertSame(1, $brand->length);

        $buttons = $document->query('.//button', $brand->item(0));
        $this->assertSame(1, $buttons->length);
        $button = $buttons->item(0);
        $this->assertSame('button', $button->getAttribute('type'));
        $this->assertSame('Collapse menu', $button->getAttribute('aria-label'));
        $this->assertSame('$store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open()', $button->getAttribute('x-on:click'));
        $this->assertSame('fi-main-sidebar', $button->getAttribute('aria-controls'));
        $this->assertSame(0, $document->query('ancestor::a', $button)->length);

        $this->assertSame(0, $document->query('.//a', $brand->item(0))->length);
        $this->assertSame(0, $document->query('//*[contains(@class,"fi-sidebar-close-collapse-sidebar-btn") or contains(@class,"fi-sidebar-open-collapse-sidebar-btn")]')->length);
        $this->assertSame(1, $document->query('.//*[contains(@class,"ifv-brand-label")]', $button)->length);
        $this->assertSame(0, $document->query('.//img[not(@alt="")]', $brand->item(0))->length);
    }

    #[DataProvider('singleResourcePermissions')]
    public function test_sidebar_contains_only_the_resources_allowed_by_shield(string $permission, string $path): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        $response = $this->actingAs($user)->get('/app');

        $response->assertOk()->assertSee('IP Address Management');
        $this->assertSame(['/app', $path], $this->linkPaths($this->sidebar($response->getContent())));
    }

    public static function singleResourcePermissions(): array
    {
        return [['ViewAny:Subnet', '/app/subnets'], ['ViewAny:IpAddress', '/app/ip-addresses']];
    }

    public function test_audit_reader_retains_collapsible_administration_without_role_or_ip_links(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('ViewAny:Activity', 'web'));

        $response = $this->actingAs($user)->get('/app');

        $response->assertOk();
        $this->assertSame(['/app', '/app/activitylogs'], $this->linkPaths($this->sidebar($response->getContent())));
    }

    #[DataProvider('activeResourcePaths')]
    public function test_active_resource_link_retains_aria_current_in_the_sidebar(string $path): void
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
        return [['/app/assets'], ['/app/subnets'], ['/app/ip-addresses'], ['/app/calendar']];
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
            if ($path !== '/app/profile') {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
