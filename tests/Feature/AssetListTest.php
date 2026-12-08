<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Models\Asset;
use App\Models\DeviceType;
use App\Models\IntuneDevice;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AssetListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    public function test_tabs_list_the_device_types_in_use_with_their_icon_and_filter_the_table(): void
    {
        $printer = DeviceType::query()->create(['name' => 'Etikettendrucker', 'icon' => 'heroicon-o-printer']);
        $clients = Asset::factory()->count(2)->create(['category' => 'client']);
        $label = Asset::factory()->create(['category' => $printer->code]);

        $page = Livewire::test(ListAssets::class);
        $tabs = $page->instance()->getTabs();

        $this->assertSame(['all', 'type-client', 'type-'.$printer->code], array_keys($tabs));
        $this->assertEquals(3, $tabs['all']->getBadge());
        $this->assertEquals(2, $tabs['type-client']->getBadge());
        $this->assertSame('heroicon-o-computer-desktop', $tabs['type-client']->getIcon());
        $this->assertSame('heroicon-o-printer', $tabs['type-'.$printer->code]->getIcon());
        $page->set('activeTab', 'type-'.$printer->code)->assertCanSeeTableRecords([$label])->assertCanNotSeeTableRecords($clients);
    }

    public function test_last_seen_shows_the_intune_check_in_and_sorts_by_it(): void
    {
        $older = Asset::factory()->create();
        $newer = Asset::factory()->create();
        $manual = Asset::factory()->create();
        IntuneDevice::factory()->create(['asset_id' => $older->id, 'data' => ['lastSyncDateTime' => '2026-12-01T08:00:00Z']]);
        IntuneDevice::factory()->create(['asset_id' => $newer->id, 'data' => ['lastSyncDateTime' => '2026-12-07T15:30:00Z']]);

        $this->assertSame('2026-12-07T15:30:00+00:00', $newer->fresh()->lastSeenAt()->toIso8601String());
        $this->assertNull($manual->fresh()->lastSeenAt());
        Livewire::test(ListAssets::class)->sortTable('last_seen', 'desc')->assertCanSeeTableRecords([$newer, $older], inOrder: true);
    }

    public function test_device_types_only_accept_offered_icons(): void
    {
        $this->expectException(ValidationException::class);

        DeviceType::query()->create(['name' => 'Unbekannt', 'icon' => 'heroicon-o-does-not-exist']);
    }
}
