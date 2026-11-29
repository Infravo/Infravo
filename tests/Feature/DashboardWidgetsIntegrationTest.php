<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LaBoiteACode\FilamentDashboardWidgets\Data\Metric;
use LaBoiteACode\FilamentDashboardWidgets\FilamentDashboardWidgetsPlugin;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\MetricWidget;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DashboardWidgetsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('panelRoles')]
    public function test_panel_loads_the_plugin_and_business_widgets_only_for_authorized_roles(string $role): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));
        $panel = Filament::getPanel('infravo');

        $response = $this->actingAs($user)->get('/infravo');

        $response->assertOk()
            ->assertSee('/css/laboiteacode/filament-dashboard-widgets/filament-dashboard-widgets.css', false);
        $response->{$role === 'super_admin' ? 'assertSee' : 'assertDontSee'}('fi-fdw-card', false);
        $this->assertInstanceOf(FilamentDashboardWidgetsPlugin::class, $panel->getPlugin('filament-dashboard-widgets'));
        $this->assertFileExists(public_path('css/laboiteacode/filament-dashboard-widgets/filament-dashboard-widgets.css'));
    }

    public function test_native_widget_can_render_and_refresh_through_livewire_with_only_explicit_test_data(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $widget = new class extends MetricWidget
        {
            protected static bool $isLazy = false;

            protected function getMetric(): Metric
            {
                return Metric::make('Technische Widget-Prüfung', 'Bereit');
            }
        };

        Livewire::test($widget)
            ->assertOk()
            ->assertSee('Technische Widget-Prüfung')
            ->assertSee('Bereit')
            ->call('$refresh')
            ->assertOk()
            ->assertSee('Bereit');
    }

    public static function panelRoles(): array
    {
        return ['administrator' => ['super_admin'], 'panel user' => ['panel_user']];
    }
}
