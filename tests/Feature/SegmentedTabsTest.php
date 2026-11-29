<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Tabs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SegmentedTabsTest extends TestCase
{
    use RefreshDatabase;

    public function test_filament_tabs_carry_the_segmented_style_class(): void
    {
        $this->assertStringContainsString('infravo-segmented', Tabs::make('View')->getExtraAttributeBag()->get('class'));
    }

    public function test_relation_manager_tabs_render_with_the_segmented_style(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $asset = Asset::factory()->create();

        $this->actingAs($user)->get('/infravo/assets/'.$asset->id)->assertOk()
            ->assertSee('infravo-segmented', false)
            ->assertSee('Contracts')->assertSee('Software');
    }
}
