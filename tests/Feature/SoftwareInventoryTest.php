<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\Assets\RelationManagers\SoftwareRelationManager;
use App\Filament\Resources\SoftwareProducts\Pages\CreateSoftwareProduct;
use App\Filament\Resources\SoftwareProducts\Pages\ViewSoftwareProduct;
use App\Filament\Resources\SoftwareProducts\RelationManagers\InstallationsRelationManager;
use App\Jobs\SyncIntuneSoftware;
use App\LicenseBalances;
use App\Models\Asset;
use App\Models\IntuneDevice;
use App\Models\Role;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\User;
use App\Services\Software\SoftwareInventory;
use App\Services\Software\SoftwarePublisher;
use Database\Seeders\SoftwarePermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SoftwareInventoryTest extends TestCase
{
    use RefreshDatabase;

    private const string TENANT = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function configureIntune(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        app(ApplicationSettings::class)->save($admin, ['intune_enabled' => true, 'intune_tenant_id' => self::TENANT,
            'intune_client_id' => '22222222-2222-4222-8222-222222222222', 'intune_client_secret' => 'synthetic-secret'], 0);
    }

    private function itUser(): User
    {
        $this->seed(SoftwarePermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('it');
        $this->actingAs($user);

        return $user;
    }

    /** @param array<string, mixed> $data */
    private function device(array $data = [], ?Asset $asset = null): IntuneDevice
    {
        return IntuneDevice::factory()->create([
            'data' => [...['deviceName' => 'CLIENT-01', 'operatingSystem' => 'Windows', 'osVersion' => '10.0.22631.4037'], ...$data],
            'asset_id' => $asset?->id,
        ]);
    }

    /** @param list<array<string, string>> $apps */
    private function fakeApps(IntuneDevice $device, array ...$responses): void
    {
        Http::preventStrayRequests();
        $sequence = Http::sequence();
        foreach ($responses as $apps) {
            $sequence->push(['value' => $apps]);
        }
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'https://graph.microsoft.com/beta/deviceManagement/managedDevices/'.$device->managed_device_id.'/detectedApps*' => $sequence]);
    }

    public function test_sync_stores_relevant_software_and_the_operating_system_but_not_noise(): void
    {
        $this->configureIntune();
        $device = $this->device();
        $this->fakeApps($device, [
            ['id' => 'a1', 'displayName' => 'Google Chrome', 'version' => '120.0.1', 'publisher' => 'Google LLC'],
            ['id' => 'a2', 'displayName' => 'Update for Windows (KB5034441)', 'version' => '1.0'],
            ['id' => 'a3', 'displayName' => 'Realtek High Definition Audio Driver', 'version' => '6.0'],
            ['id' => 'a4', 'displayName' => 'Microsoft Visual C++ 2015-2022 Redistributable (x64)', 'version' => '14.38'],
        ]);

        $result = app(SoftwareInventory::class)->sync();

        $this->assertSame(['devices' => 1, 'failed' => 0, 'changed' => 2], $result);
        $this->assertEqualsCanonicalizing(['Google Chrome', 'Windows 11'], SoftwareProduct::pluck('name')->all());
        $chrome = SoftwareProduct::where('name', 'Google Chrome')->sole();
        $this->assertSame('Google LLC', $chrome->vendor);
        $this->assertSame('intune', $chrome->source);
        $this->assertSame('120.0.1', $chrome->installations()->sole()->version);
        $this->assertSame('10.0.22631.4037', SoftwareProduct::where('name', 'Windows 11')->sole()->installations()->sole()->version);
        $this->assertNotNull($device->fresh()->software_synced_at);
    }

    /** @return array<string, array{?string, ?string}> */
    public static function publishers(): array
    {
        return [
            'certificate subject' => ['CN=Adobe Inc., OU=Acrobat DC, O=Adobe Inc., L=San Jose, S=California, C=US', 'Adobe Inc.'],
            'organisation before common name' => ['CN=Microsoft Windows, O=Microsoft Corporation, L=Redmond, S=Washington, C=US', 'Microsoft Corporation'],
            'Apple developer certificate' => ['CN=Developer ID Application: Google LLC (EQHXZ8M8AV), OU=EQHXZ8M8AV', 'Google LLC'],
            'quoted value' => ['O="Zoom Video Communications, Inc.", C=US', 'Zoom Video Communications, Inc.'],
            'escaped comma' => ['CN=Muster\, Beispiel GmbH, C=DE', 'Muster, Beispiel GmbH'],
            'unescaped comma' => ['CN=Adobe Systems, Incorporated, OU=Acrobat', 'Adobe Systems, Incorporated'],
            'plus in the name' => ['CN=Notepad++, O=Notepad++, C=FR', 'Notepad++'],
            'plain name' => ['  Google LLC ', 'Google LLC'],
            'plain name with equals sign' => ['Company = Example', 'Company = Example'],
            'subject without a name' => ['C=US', null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('publishers')]
    public function test_publishers_reported_as_certificate_subjects_are_reduced_to_the_manufacturer(?string $publisher, ?string $expected): void
    {
        $this->assertSame($expected, SoftwarePublisher::name($publisher));
    }

    public function test_sync_and_the_migration_store_only_the_manufacturer_of_certificate_subjects(): void
    {
        $this->configureIntune();
        $device = $this->device();
        $this->fakeApps($device, [['id' => 'a1', 'displayName' => 'Adobe Acrobat (64-bit)', 'version' => '25.1', 'publisher' => 'CN=Adobe Inc., OU=Acrobat DC, O=Adobe Inc., L=San Jose, S=California, C=US']]);
        $stored = SoftwareProduct::factory()->fromIntune()->create(['vendor' => 'CN=Mozilla Corporation, OU=Firefox Engineering Operations, O=Mozilla Corporation, C=US']);
        $manual = SoftwareProduct::factory()->create(['vendor' => 'DATEV eG']);

        app(SoftwareInventory::class)->sync();
        (require database_path('migrations/2026_12_09_132214_normalize_software_product_vendors.php'))->up();

        $this->assertSame('Adobe Inc.', SoftwareProduct::where('name', 'Adobe Acrobat (64-bit)')->sole()->vendor);
        $this->assertSame('Mozilla Corporation', $stored->fresh()->vendor);
        $this->assertSame('DATEV eG', $manual->fresh()->vendor);
    }

    public function test_sync_updates_versions_and_removes_uninstalled_software_after_the_stale_window(): void
    {
        $this->configureIntune();
        $device = $this->device(['operatingSystem' => 'macOS', 'osVersion' => '14.2']);
        $this->fakeApps($device,
            [['id' => 'a1', 'displayName' => 'Firefox', 'version' => '120'], ['id' => 'a2', 'displayName' => 'Slack', 'version' => '4.1']],
            [['id' => 'a1', 'displayName' => 'Firefox', 'version' => '121']]);
        app(SoftwareInventory::class)->sync();

        $this->assertSame(['devices' => 0, 'failed' => 0, 'changed' => 0], app(SoftwareInventory::class)->sync());

        $this->travel(7)->hours();
        $this->assertSame(['devices' => 1, 'failed' => 0, 'changed' => 3], app(SoftwareInventory::class)->sync());
        $this->assertEqualsCanonicalizing(['Firefox 121', 'macOS 14.2'], SoftwareInstallation::with('product')->get()->map(fn (SoftwareInstallation $i): string => $i->product->name.' '.$i->version)->all());
    }

    public function test_failed_device_requests_are_retried_and_do_not_wipe_existing_software(): void
    {
        $this->configureIntune();
        $device = $this->device();
        SoftwareInstallation::factory()->create(['software_product_id' => SoftwareProduct::factory()->fromIntune(), 'intune_device_id' => $device->id, 'source' => 'intune']);
        Http::preventStrayRequests();
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'https://graph.microsoft.com/*' => Http::response([], 500)]);

        $this->assertSame(['devices' => 0, 'failed' => 1, 'changed' => 0], app(SoftwareInventory::class)->sync());

        $this->assertNull($device->fresh()->software_synced_at);
        $this->assertSame(1, SoftwareInstallation::count());
    }

    public function test_a_refused_request_ends_the_run_and_settings_explain_the_missing_permission(): void
    {
        $this->configureIntune();
        $this->device();
        $this->device();
        Http::preventStrayRequests();
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'https://graph.microsoft.com/*' => Http::response([], 401)]);

        $this->assertSame(['devices' => 0, 'failed' => 1, 'changed' => 0], app(SoftwareInventory::class)->sync());

        Http::assertSentCount(2);
        $this->assertSame(401, SoftwareInventory::status(self::TENANT)['error']['status']);
        Livewire::withQueryParams(['section' => 'software'])->test(Settings::class)
            ->assertSee('0 of 2 Intune devices up to date · 2 waiting')
            ->assertSee('Microsoft refused access (HTTP 401). The app registration needs the application permission DeviceManagementManagedDevices.Read.All');
    }

    public function test_graph_errors_keep_microsofts_explanation_for_the_settings(): void
    {
        $this->configureIntune();
        $this->device();
        Http::preventStrayRequests();
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'https://graph.microsoft.com/*' => Http::response(['error' => ['code' => 'BadRequest', 'message' => "Resource not found for the segment\n'detectedApps'."]], 400)]);

        app(SoftwareInventory::class)->sync();

        $this->assertSame("BadRequest: Resource not found for the segment 'detectedApps'.", SoftwareInventory::status(self::TENANT)['error']['detail']);
        Livewire::withQueryParams(['section' => 'software'])->test(Settings::class)
            ->assertSee('Intune request failed (HTTP 400).')->assertSee("Microsoft says: BadRequest: Resource not found for the segment 'detectedApps'.", escape: true);
    }

    public function test_a_successful_run_clears_the_last_error(): void
    {
        $this->configureIntune();
        $device = $this->device();
        $this->fakeApps($device, [['id' => 'a1', 'displayName' => 'Firefox', 'version' => '120']]);
        Cache::forever('intune:software:'.self::TENANT, ['at' => now()->toIso8601String(), 'devices' => 0, 'failed' => 1, 'changed' => 0,
            'error' => ['status' => 401, 'message' => 'refused', 'at' => now()->toIso8601String()]]);

        app(SoftwareInventory::class)->sync();

        $this->assertNull(SoftwareInventory::status(self::TENANT)['error']);
        $this->assertSame(1, SoftwareInventory::status(self::TENANT)['devices']);
    }

    public function test_sync_now_makes_every_device_due_and_starts_the_job(): void
    {
        $this->configureIntune();
        $device = $this->device();
        $device->forceFill(['software_synced_at' => now()->subHour()])->save();
        $this->assertSame(['total' => 1, 'waiting' => 0], app(SoftwareInventory::class)->progress(self::TENANT));
        Queue::fake();

        Livewire::withQueryParams(['section' => 'software'])->test(Settings::class)->call('syncSoftware')->assertNotified(__('Software sync started'));

        Queue::assertPushed(SyncIntuneSoftware::class);
        $this->assertSame(['total' => 1, 'waiting' => 1], app(SoftwareInventory::class)->progress(self::TENANT));
        $this->fakeApps($device, [['id' => 'a1', 'displayName' => 'Firefox', 'version' => '120']]);
        $this->assertSame(1, app(SoftwareInventory::class)->sync()['devices']);
        $this->assertSame(['total' => 1, 'waiting' => 0], app(SoftwareInventory::class)->progress(self::TENANT));
    }

    public function test_the_job_reads_several_batches_in_one_run(): void
    {
        $this->configureIntune();
        IntuneDevice::factory()->count(SoftwareInventory::BATCH_SIZE + 5)->create();
        Http::preventStrayRequests();
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'https://graph.microsoft.com/*' => Http::response(['value' => [['id' => 'a1', 'displayName' => 'Firefox', 'version' => '120']]])]);

        app()->call([new SyncIntuneSoftware, 'handle']);

        $this->assertSame(['total' => SoftwareInventory::BATCH_SIZE + 5, 'waiting' => 0], app(SoftwareInventory::class)->progress(self::TENANT));
        $this->assertFalse(SyncIntuneSoftware::isRunning(self::TENANT));
    }

    public function test_installations_of_devices_missing_in_intune_are_removed(): void
    {
        $this->configureIntune();
        $gone = $this->device();
        $gone->forceFill(['is_present' => false])->save();
        SoftwareInstallation::factory()->create(['software_product_id' => SoftwareProduct::factory(), 'intune_device_id' => $gone->id, 'source' => 'intune']);
        $manual = SoftwareInstallation::factory()->create(['software_product_id' => SoftwareProduct::factory()]);
        Http::preventStrayRequests();
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token'])]);

        app(SoftwareInventory::class)->sync();

        $this->assertSame([$manual->id], SoftwareInstallation::pluck('id')->all());
    }

    public function test_it_role_manages_software_and_enters_manual_installations(): void
    {
        $this->itUser();
        $asset = Asset::factory()->create();

        Livewire::test(CreateSoftwareProduct::class)->fillForm(['name' => '  Datev Pro  ', 'vendor' => 'DATEV eG', 'aliases' => ['DATEV Kanzlei']])
            ->call('create')->assertHasNoFormErrors();
        $product = SoftwareProduct::sole();
        $this->assertSame('Datev Pro', $product->name);
        $this->assertSame('manual', $product->source);

        Livewire::withoutLazyLoading()->test(InstallationsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewSoftwareProduct::class])
            ->callAction(TestAction::make('create')->table(), ['version' => '9.1', 'asset_id' => $asset->id, 'note' => 'Server'])->assertHasNoFormErrors();

        $installation = $product->installations()->sole();
        $this->assertSame(['9.1', 'manual', $asset->id], [$installation->version, $installation->source, $installation->asset_id]);
        Livewire::withoutLazyLoading()->test(SoftwareRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])->assertCanSeeTableRecords([$installation]);
    }

    public function test_intune_installations_cannot_be_edited_or_deleted_even_by_administrators(): void
    {
        $this->configureIntune();
        $device = $this->device();
        $product = SoftwareProduct::factory()->fromIntune()->create();
        $intune = SoftwareInstallation::factory()->create(['software_product_id' => $product->id, 'intune_device_id' => $device->id, 'source' => 'intune']);
        $manual = SoftwareInstallation::factory()->create(['software_product_id' => $product->id]);

        $manager = fn () => Livewire::withoutLazyLoading()->test(InstallationsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewSoftwareProduct::class]);
        $manager()->assertTableActionVisible('edit', $manual);
        $manager()->assertTableActionVisible('delete', $manual);
        $manager()->assertTableActionHidden('edit', $intune);
        $manager()->assertTableActionHidden('delete', $intune);
        $this->assertModelExists($intune);
        $this->assertModelExists($manual);
    }

    public function test_asset_software_tab_includes_software_reported_by_its_linked_intune_device(): void
    {
        $this->itUser();
        $asset = Asset::factory()->create();
        $device = $this->device(asset: $asset);
        $intune = SoftwareInstallation::factory()->create(['software_product_id' => SoftwareProduct::factory()->fromIntune(), 'intune_device_id' => $device->id, 'source' => 'intune']);
        $other = SoftwareInstallation::factory()->create(['software_product_id' => SoftwareProduct::factory()->fromIntune(), 'intune_device_id' => $this->device()->id, 'source' => 'intune']);

        Livewire::withoutLazyLoading()->test(SoftwareRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
            ->assertCanSeeTableRecords([$intune])->assertCanNotSeeTableRecords([$other]);
    }

    public function test_software_can_be_added_edited_and_removed_on_a_device_from_its_software_tab(): void
    {
        $this->itUser();
        $asset = Asset::factory()->create();
        $product = SoftwareProduct::factory()->create(['name' => 'Datev Pro']);
        $manager = fn () => Livewire::withoutLazyLoading()->test(SoftwareRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class]);

        $manager()->assertActionVisible(TestAction::make('create')->table())
            ->callAction(TestAction::make('create')->table(), ['software_product_id' => $product->id, 'version' => ' 9.1 ', 'note' => 'Lizenz im Büro'])->assertHasNoFormErrors();

        $installation = $asset->softwareInstallations()->sole();
        $this->assertSame([$product->id, '9.1', 'manual'], [$installation->software_product_id, $installation->version, $installation->source]);

        $manager()->callAction(TestAction::make('create')->table(), ['software_product_id' => $product->id, 'version' => '9.1'])
            ->assertHasActionErrors(['software_product_id']);
        $this->assertSame(1, $asset->softwareInstallations()->count());

        $manager()->assertTableActionVisible('edit', $installation)->callAction(TestAction::make('edit')->table($installation), ['version' => '9.2'])->assertHasNoFormErrors();
        $this->assertSame('9.2', $installation->fresh()->version);
        $this->assertSame($product->id, $installation->fresh()->software_product_id);
        $manager()->callAction(TestAction::make('delete')->table($installation->fresh()));
        $this->assertModelMissing($installation);
    }

    public function test_deleting_a_device_removes_its_manual_software_so_it_no_longer_uses_licenses(): void
    {
        $asset = Asset::factory()->create();
        $product = SoftwareProduct::factory()->create();
        SoftwareLicense::factory()->create(['software_product_id' => $product->id, 'seats' => 5]);
        $manual = SoftwareInstallation::factory()->create(['software_product_id' => $product->id, 'asset_id' => $asset->id]);
        $intune = SoftwareInstallation::factory()->create(['software_product_id' => $product->id, 'asset_id' => $asset->id,
            'source' => 'intune', 'intune_device_id' => $this->device(asset: $asset)->id]);
        $this->assertSame(2, (new LicenseBalances)->for($product->id)['installed']);

        $asset->delete();

        $this->assertModelMissing($manual);
        $this->assertNull($intune->fresh()->asset_id);
        $this->assertSame(1, (new LicenseBalances)->for($product->id)['installed']);
    }

    public function test_intune_software_on_a_device_stays_read_only_and_readers_cannot_add_software(): void
    {
        $this->itUser();
        $asset = Asset::factory()->create();
        $intune = SoftwareInstallation::factory()->create(['software_product_id' => SoftwareProduct::factory()->fromIntune(), 'intune_device_id' => $this->device(asset: $asset)->id, 'source' => 'intune']);

        Livewire::withoutLazyLoading()->test(SoftwareRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
            ->assertTableActionHidden('edit', $intune)->assertTableActionHidden('delete', $intune);

        $reader = User::factory()->create();
        $reader->assignRole(Role::findOrCreate('panel_user', 'web'));
        $reader->givePermissionTo(Permission::findOrCreate('ViewAny:SoftwareProduct', 'web'), Permission::findOrCreate('View:SoftwareProduct', 'web'), Permission::findOrCreate('ViewAny:Asset', 'web'), Permission::findOrCreate('View:Asset', 'web'));
        $this->actingAs($reader);
        Livewire::withoutLazyLoading()->test(SoftwareRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
            ->assertActionHidden(TestAction::make('create')->table());
    }

    public function test_users_without_software_permissions_cannot_open_the_software_area(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);

        $this->get('/app/software-products')->assertForbidden();
        $this->get('/app/software-advisory-matches')->assertForbidden();
    }
}
