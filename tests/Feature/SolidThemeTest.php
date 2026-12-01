<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Providers\Filament\InfravoPanelProvider;
use DOMDocument;
use DOMXPath;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

class SolidThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_uses_the_solid_theme_and_keeps_search_profile_and_brand_accessible(): void
    {
        app(PanelRegistry::class)->register((new InfravoPanelProvider($this->app))->panel(Panel::make()));
        $user = User::factory()->create(['name' => 'Jana Betrieb']);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $response = $this->actingAs($user)->get('/app');

        $response->assertOk()->assertSee(Vite::asset('resources/css/filament/solid/theme.css'), false)->assertSee('Jana Betrieb')->assertSee('Mobile menu bar');
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $this->assertSame(0, $xpath->query('//nav[@aria-label="Topbar"]')->length);
        $this->assertSame(1, $xpath->query('//input[@type="search"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//button[contains(@class,"ifv-search-trigger")]')->length);
        $this->assertSame(1, $xpath->query('//*[contains(@class,"ifv-command-palette-panel")]//input[@type="search"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//*[contains(@class,"fi-sidebar-footer")]//button[contains(@class,"fi-user-menu-trigger")]')->length);
        $this->assertSame(1, $xpath->query('//*[contains(@class,"solid-mobile-header")]//button[@aria-controls="fi-main-sidebar"]')->length);
    }

    public function test_guests_still_reach_the_native_login(): void
    {
        $this->get('/app')->assertRedirect('/app/login');
        $this->get('/app/login')->assertOk()->assertSee('Sign in')->assertSee('Infravo')->assertDontSee('solid-mobile-header');
    }
}
