<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\SoftwareProducts\Pages\ListSoftwareProducts;
use App\Models\Asset;
use App\Models\Role;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TableExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    private function downloaded(mixed $component): string
    {
        $effects = $component->effects;
        $this->assertArrayHasKey('download', $effects);

        return base64_decode($effects['download']['content']);
    }

    public function test_asset_export_respects_the_active_filter_and_neutralizes_formulas(): void
    {
        $this->administrator();
        Asset::factory()->create(['asset_tag' => 'INV-1', 'name' => '=HYPERLINK("http://example.test")', 'status' => 'in_use']);
        Asset::factory()->create(['asset_tag' => 'INV-2', 'name' => 'Lager-Notebook', 'status' => 'in_stock']);

        $component = Livewire::test(ListAssets::class)->filterTable('status', 'in_use')->callAction('exportCsv');
        $csv = $this->downloaded($component);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Asset tag";', $csv);
        $this->assertStringContainsString('INV-1', $csv);
        $this->assertStringNotContainsString('INV-2', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(';=HYPERLINK', $csv);
    }

    public function test_software_installation_export_lists_product_version_and_device(): void
    {
        $this->administrator();
        $asset = Asset::factory()->create(['name' => 'CLIENT-01']);
        $product = SoftwareProduct::factory()->create(['name' => 'Beispiel-Tool', 'vendor' => 'Muster AG']);
        SoftwareInstallation::factory()->create(['software_product_id' => $product->id, 'asset_id' => $asset->id, 'version' => '2.4.1']);

        $csv = $this->downloaded(Livewire::test(ListSoftwareProducts::class)->callAction('exportInstallations'));

        $this->assertStringContainsString('Software;Manufacturer;Version;Device;Source;"Last seen"', $csv);
        $this->assertStringContainsString('Beispiel-Tool;"Muster AG";2.4.1;CLIENT-01;Manual', $csv);
    }

    public function test_users_without_read_access_do_not_get_the_export(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);

        $this->get('/infravo/assets')->assertForbidden();
    }
}
