<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Widgets\IntuneComplianceOverview;
use App\IntuneCompliance;
use App\Models\Asset;
use App\Models\IntuneDevice;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class IntuneComplianceTest extends TestCase
{
    use RefreshDatabase;

    private const string TENANT = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        app(ApplicationSettings::class)->save($admin, ['intune_enabled' => true, 'intune_tenant_id' => self::TENANT,
            'intune_client_id' => '22222222-2222-4222-8222-222222222222', 'intune_client_secret' => 'synthetic-secret'], 0);
    }

    /** @param array<string, mixed> $data */
    private function device(array $data, bool $linked = true): IntuneDevice
    {
        return IntuneDevice::factory()->create([
            'tenant_id' => self::TENANT,
            'asset_id' => $linked ? Asset::factory()->create()->id : null,
            'data' => [...['complianceState' => 'compliant', 'isEncrypted' => true, 'lastSyncDateTime' => now()->subHour()->toIso8601ZuluString(),
                'totalStorageSpaceInBytes' => 512_000_000_000, 'freeStorageSpaceInBytes' => 200_000_000_000], ...$data],
        ]);
    }

    public function test_summary_counts_each_finding_and_unlinked_devices(): void
    {
        $this->device([]);
        $this->device(['complianceState' => 'noncompliant']);
        $this->device(['isEncrypted' => false, 'lastSyncDateTime' => now()->subDays(45)->toIso8601ZuluString()]);
        $this->device(['freeStorageSpaceInBytes' => 20_000_000_000], linked: false);
        IntuneDevice::factory()->create(['tenant_id' => self::TENANT, 'is_present' => false, 'data' => ['complianceState' => 'noncompliant']]);

        $summary = IntuneCompliance::summary();

        $this->assertSame(4, $summary['devices']);
        $this->assertSame(['noncompliant' => 1, 'unencrypted' => 1, 'stale' => 1, 'low_storage' => 1], $summary['counts']);
        $this->assertSame(1, $summary['unlinked']);
    }

    public function test_asset_list_filters_by_intune_finding_and_lists_clients_without_intune(): void
    {
        $compliant = $this->device([]);
        $broken = $this->device(['complianceState' => 'noncompliant']);
        $orphan = Asset::factory()->create(['category' => 'client', 'status' => 'in_use']);

        Livewire::test(ListAssets::class)->filterTable('intune_state', 'noncompliant')
            ->assertCanSeeTableRecords([$broken->asset])->assertCanNotSeeTableRecords([$compliant->asset, $orphan])
            ->filterTable('intune_state', 'no_intune')->assertCanSeeTableRecords([$orphan])->assertCanNotSeeTableRecords([$broken->asset]);
    }

    public function test_dashboard_widget_is_shown_with_intune_and_read_access_and_flags_problems(): void
    {
        $this->device(['complianceState' => 'noncompliant']);

        $this->assertTrue(IntuneComplianceOverview::canView());
        Livewire::test(IntuneComplianceOverview::class)->assertOk()->assertSee('Not compliant')->assertSee('1 of 1 devices')->assertSee('No issues');

        app(ApplicationSettings::class)->save(auth()->user(), ['intune_enabled' => false, 'intune_tenant_id' => null, 'intune_client_id' => null], 1);
        $this->assertFalse(IntuneComplianceOverview::canView());
    }
}
