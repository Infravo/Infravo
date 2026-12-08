<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Jobs\SyncIntuneDevices;
use App\Models\ApplicationSetting;
use App\Models\Asset;
use App\Models\DeviceType;
use App\Models\IntuneDevice;
use App\Models\Role;
use App\Models\User;
use App\Services\Intune\Inventory;
use Database\Factories\WorkflowFactory;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Packstub\Flow\Nodes\Triggers\RecordCreated;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class IntuneIntegrationTest extends TestCase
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

    private function configure(): void
    {
        app(ApplicationSettings::class)->save($this->administrator(), ['intune_enabled' => true,
            'intune_tenant_id' => '11111111-1111-4111-8111-111111111111', 'intune_client_id' => '22222222-2222-4222-8222-222222222222',
            'intune_client_secret' => 'synthetic-intune-secret'], 0);
    }

    private function fakeGraph(array $devices, ?string $next = null): void
    {
        Http::preventStrayRequests();
        Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'graph.microsoft.com/*' => Http::response(array_filter(['value' => $devices, '@odata.nextLink' => $next], fn ($value): bool => $value !== null))]);
    }

    private function device(string $serial, string $id = '33333333-3333-4333-8333-333333333333'): array
    {
        return ['id' => $id, 'serialNumber' => $serial, 'deviceName' => 'REMOTE-NAME', 'operatingSystem' => 'Windows',
            'osVersion' => '10.0.26100', 'isEncrypted' => true, 'activationLockBypassCode' => 'never-store-this'];
    }

    public function test_admin_can_save_intune_settings_without_exposing_or_losing_the_secret(): void
    {
        $this->administrator();
        Livewire::withQueryParams(['section' => 'intune'])->test(Settings::class)->fillForm([
            'intune_enabled' => true, 'intune_tenant_id' => '11111111-1111-4111-8111-111111111111',
            'intune_client_id' => '22222222-2222-4222-8222-222222222222', 'intune_client_secret' => 'synthetic-intune-secret',
        ])->call('save')->assertHasNoFormErrors();

        $this->assertStringNotContainsString('synthetic-intune-secret', DB::table('application_settings')->value('secrets'));
        $this->assertNull(app(ApplicationSettings::class)->formData()['intune_client_secret']);
        app(ApplicationSettings::class)->save(auth()->user(), ['app_name' => 'Infravo Test'], 1);
        $this->assertSame('synthetic-intune-secret', ApplicationSetting::sole()->secrets['intune_client_secret']);
        $this->get('/app/settings?section=intune')->assertOk()->assertSee('Microsoft Intune')->assertDontSee('synthetic-intune-secret');
    }

    public function test_clearing_credentials_is_rejected_while_enabled(): void
    {
        $this->configure();
        $this->expectException(ValidationException::class);
        try {
            app(ApplicationSettings::class)->save(auth()->user(), ['clear_intune_secret' => true], 1);
        } finally {
            $this->assertSame('synthetic-intune-secret', ApplicationSetting::sole()->secrets['intune_client_secret']);
        }
    }

    public function test_non_admin_cannot_access_or_start_intune_sync(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);
        Queue::fake();

        $this->get('/app/settings?section=intune')->assertForbidden();
        Livewire::withQueryParams(['section' => 'intune'])->test(Settings::class)->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_saved_connection_can_be_tested_and_inventory_queued(): void
    {
        $this->configure();
        $this->fakeGraph([]);
        Queue::fake();

        Livewire::withQueryParams(['section' => 'intune'])->test(Settings::class)->call('testIntune')->assertNotified('Connection test')
            ->call('syncIntune')->assertNotified('Intune import scheduled');

        Queue::assertPushed(SyncIntuneDevices::class);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/managedDevices') && $request->hasHeader('Authorization', 'Bearer synthetic-token'));
    }

    public function test_inventory_matches_unique_serials_without_overwriting_inventory_or_storing_secrets(): void
    {
        $this->configure();
        $asset = Asset::factory()->create(['serial_number' => ' sn-123 ', 'name' => 'Mein Inventarname']);
        Http::preventStrayRequests();
        Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'graph.microsoft.com/*' => Http::sequence()->push(['value' => [$this->device('SN-123')]])->push(['value' => []])]);

        $result = app(Inventory::class)->sync();

        $this->assertSame(['devices' => 1, 'linked' => 1, 'unmatched' => 0, 'created' => 0, 'updated' => 1], $result);
        $device = $asset->fresh()->intuneDevice;
        $this->assertSame('REMOTE-NAME', $device->data['deviceName']);
        $this->assertArrayNotHasKey('activationLockBypassCode', $device->data);
        $this->assertSame('Mein Inventarname', $asset->fresh()->name);
        app(Inventory::class)->sync();
        $this->assertFalse($device->fresh()->is_present);
        $this->assertSame($asset->id, $device->fresh()->asset_id);
    }

    public function test_duplicate_or_placeholder_serials_create_separate_assets_without_guessing_existing_matches(): void
    {
        $this->configure();
        Asset::factory()->count(2)->create(['serial_number' => 'DUPLICATE']);
        Asset::factory()->create(['serial_number' => 'UNKNOWN']);
        $this->fakeGraph([$this->device('DUPLICATE'), $this->device('UNKNOWN', '44444444-4444-4444-8444-444444444444')]);

        app(Inventory::class)->sync();

        $this->assertDatabaseCount('intune_devices', 2);
        $this->assertSame(2, IntuneDevice::whereNotNull('asset_id')->count());
        $this->assertDatabaseCount('assets', 5);
        $this->assertSame(0, Asset::where('asset_tag', 'not like', 'INT-%')->whereHas('intuneDevice')->count());
    }

    public function test_imported_devices_get_a_short_tag_hashed_from_the_serial_number(): void
    {
        $this->configure();
        $expected = Inventory::assetTag('5CG1234XY');
        $taken = Inventory::assetTag('SN-TAKEN');
        Asset::factory()->create(['asset_tag' => $taken, 'serial_number' => 'OTHER']);
        $this->fakeGraph([
            $this->device(' 5cg1234xy '),
            $this->device('UNKNOWN', '44444444-4444-4444-8444-444444444444'),
            $this->device('sn-taken', '55555555-5555-4555-8555-555555555555'),
        ]);

        app(Inventory::class)->sync();

        $tags = IntuneDevice::with('asset')->get()->mapWithKeys(fn (IntuneDevice $device): array => [$device->managed_device_id => $device->asset->asset_tag]);
        $this->assertMatchesRegularExpression('/^INT-[A-HJKMNP-Z2-9]{8}$/', $expected);
        $this->assertSame($expected, $tags['33333333-3333-4333-8333-333333333333']);
        $this->assertStringNotContainsString('5CG', $expected);
        $this->assertNotSame($expected, Inventory::assetTag('5CG1234XZ'));
        foreach (['44444444-4444-4444-8444-444444444444', '55555555-5555-4555-8555-555555555555'] as $id) {
            $this->assertMatchesRegularExpression('/^INT-[A-HJKMNP-Z2-9]{8}$/', $tags[$id]);
            $this->assertNotSame($taken, $tags[$id]);
        }
    }

    public function test_the_update_replaces_long_intune_tags_and_keeps_tags_changed_by_hand(): void
    {
        $ulid = 'INT-'.Str::ulid();
        $imported = Asset::factory()->create(['asset_tag' => $ulid, 'serial_number' => 'PF3XK2LM']);
        $withoutSerial = Asset::factory()->create(['asset_tag' => 'INT-'.Str::ulid(), 'serial_number' => null]);
        $renamed = Asset::factory()->create(['asset_tag' => 'INT-NOTEBOOK-EMPFANG', 'serial_number' => 'ABC']);
        $expected = Inventory::assetTag('PF3XK2LM');

        (require database_path('migrations/2026_12_08_100516_shorten_intune_asset_tags.php'))->up();

        $this->assertSame($expected, $imported->fresh()->asset_tag);
        $this->assertMatchesRegularExpression('/^INT-[A-HJKMNP-Z2-9]{8}$/', $withoutSerial->fresh()->asset_tag);
        $this->assertSame('INT-NOTEBOOK-EMPFANG', $renamed->fresh()->asset_tag);
        $activity = Activity::query()->where('subject_type', Asset::class)->where('subject_id', $imported->id)->latest('id')->first();
        $this->assertSame(['attributes' => ['asset_tag' => $expected], 'old' => ['asset_tag' => $ulid]], $activity->attribute_changes->all());
    }

    public function test_duplicate_remote_serials_and_foreign_tenant_bindings_import_as_separate_assets(): void
    {
        $this->configure();
        $asset = Asset::factory()->create(['serial_number' => 'ONE']);
        IntuneDevice::factory()->create(['asset_id' => $asset->id, 'tenant_id' => '99999999-9999-4999-8999-999999999999']);
        Asset::factory()->create(['serial_number' => 'TWO']);
        $this->fakeGraph([$this->device('ONE'), $this->device('TWO', '44444444-4444-4444-8444-444444444444'), $this->device('TWO', '55555555-5555-4555-8555-555555555555')]);

        $result = app(Inventory::class)->sync();

        $this->assertSame(3, $result['linked']);
        $this->assertSame(3, $result['created']);
        $this->assertSame(4, IntuneDevice::whereNotNull('asset_id')->count());
        $this->assertSame('99999999-9999-4999-8999-999999999999', $asset->fresh()->intuneDevice->tenant_id);
        $this->assertDatabaseCount('assets', 5);
    }

    #[DataProvider('unsafeLinks')]
    public function test_unsafe_pagination_is_rejected_without_sending_credentials_or_replacing_inventory(string $next): void
    {
        $this->configure();
        $existing = IntuneDevice::factory()->create();
        $this->fakeGraph([$this->device('SN-1')], $next);
        $this->expectException(ValidationException::class);

        try {
            app(Inventory::class)->sync();
        } finally {
            Http::assertSentCount(2);
            $this->assertDatabaseCount('intune_devices', 1);
            $this->assertTrue($existing->fresh()->is_present);
        }
    }

    public static function unsafeLinks(): array
    {
        return [['https://evil.example.test/steal'], ['https://graph.microsoft.com/v1.0/users'], ['https://user@graph.microsoft.com/v1.0/deviceManagement/managedDevices']];
    }

    public function test_valid_graph_pagination_is_fully_imported(): void
    {
        $this->configure();
        Http::preventStrayRequests();
        Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'graph.microsoft.com/*' => Http::sequence()->push(['value' => [$this->device('ONE')], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/deviceManagement/managedDevices?$skiptoken=next'])
                ->push(['value' => [$this->device('TWO', '44444444-4444-4444-8444-444444444444')]])]);

        $result = app(Inventory::class)->sync();

        $this->assertSame(2, $result['devices']);
        $this->assertDatabaseCount('intune_devices', 2);
        $this->assertDatabaseCount('assets', 2);
        Http::assertSentCount(3);
    }

    public function test_admin_can_manually_link_a_device_and_read_the_intune_snapshot(): void
    {
        $this->configure();
        $asset = Asset::factory()->create();
        $device = IntuneDevice::factory()->create(['data' => ['deviceName' => 'WIN-TEST', 'operatingSystem' => 'Windows', 'isEncrypted' => true]]);

        Livewire::test(ViewAsset::class, ['record' => $asset->id])->mountAction('linkIntuneDevice')
            ->fillForm(['device_id' => $device->id])->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame($asset->id, $device->fresh()->asset_id);
        $this->get('/app/assets/'.$asset->id)->assertOk()->assertSee('WIN-TEST')->assertSee('Encrypted');
    }

    public function test_manual_assignment_cannot_take_another_assets_device_or_a_foreign_tenant_device(): void
    {
        $this->configure();
        $asset = Asset::factory()->create();
        $other = Asset::factory()->create();
        $occupied = IntuneDevice::factory()->create(['asset_id' => $other->id]);
        $foreign = IntuneDevice::factory()->create(['tenant_id' => '99999999-9999-4999-8999-999999999999']);

        foreach ([$occupied, $foreign] as $device) {
            Livewire::test(ViewAsset::class, ['record' => $asset->id])->mountAction('linkIntuneDevice')
                ->fillForm(['device_id' => $device->id])->callMountedAction()->assertHasFormErrors(['device_id']);
        }

        $this->assertNull($asset->fresh()->intuneDevice);
        $this->assertSame($other->id, $occupied->fresh()->asset_id);
        $this->assertNull($foreign->fresh()->asset_id);
    }

    public function test_disabled_intune_reports_setup_hint_without_queueing_a_sync(): void
    {
        $this->administrator();
        Queue::fake();

        Livewire::withQueryParams(['section' => 'intune'])->test(Settings::class)->call('syncIntune')->assertNotified('Intune not ready yet');

        Queue::assertNothingPushed();
    }

    public function test_sync_worker_records_completed_inventory_status(): void
    {
        $this->configure();
        $this->fakeGraph([$this->device('SN-ONE')]);

        (new SyncIntuneDevices)->handle(app(Inventory::class));

        $this->assertSame('completed', Cache::get('intune:sync-job:11111111-1111-4111-8111-111111111111')['status']);
        $this->assertDatabaseCount('intune_devices', 1);
        Http::assertSentCount(2);
    }

    public function test_sync_worker_marks_connection_failure_without_importing_partial_data(): void
    {
        $this->configure();
        Http::preventStrayRequests();
        Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client'], 401)]);
        $this->expectException(ValidationException::class);

        try {
            (new SyncIntuneDevices)->handle(app(Inventory::class));
        } finally {
            $this->assertSame('failed', Cache::get('intune:sync-job:11111111-1111-4111-8111-111111111111')['status']);
            $this->assertDatabaseCount('intune_devices', 0);
            Http::assertSentCount(1);
        }
    }

    public function test_all_operating_systems_are_imported_and_repeated_imports_reuse_the_same_assets(): void
    {
        $this->configure();
        $platforms = ['Windows' => 'client', 'macOS' => 'client', 'Linux' => 'client', 'Android' => 'phone', 'iOS' => 'phone', 'ChromeOS' => 'other'];
        $devices = [];
        foreach (array_keys($platforms) as $index => $platform) {
            $devices[] = [...$this->device('', sprintf('33333333-3333-4333-8333-%012d', $index + 1)), 'operatingSystem' => $platform,
                'deviceName' => 'Gerät '.$platform];
        }
        $this->fakeGraph($devices);

        $first = app(Inventory::class)->sync();
        $ids = IntuneDevice::orderBy('managed_device_id')->pluck('asset_id', 'managed_device_id')->all();
        $manual = Asset::firstOrFail();
        $manual->update(['name' => 'Manuell benannt', 'department' => 'Verwaltung']);
        $second = app(Inventory::class)->sync();

        $this->assertSame(6, $first['created']);
        $this->assertSame(['devices' => 6, 'linked' => 6, 'unmatched' => 0, 'created' => 0, 'updated' => 0], $second);
        $this->assertDatabaseCount('assets', 6);
        $this->assertSame($ids, IntuneDevice::orderBy('managed_device_id')->pluck('asset_id', 'managed_device_id')->all());
        $this->assertSame('Manuell benannt', $manual->fresh()->name);
        $this->assertSame('Verwaltung', $manual->fresh()->department);
        foreach (IntuneDevice::with('asset')->get() as $device) {
            $this->assertSame($platforms[$device->data['operatingSystem']], $device->asset->category);
            $this->assertNull($device->asset->serial_number);
            $this->assertStringStartsWith('INT-', $device->asset->asset_tag);
        }
    }

    public function test_new_assets_receive_hardware_assignment_and_normalized_mac_details(): void
    {
        $this->configure();
        $this->fakeGraph([[...$this->device('SN-NEW'), 'deviceName' => ' Notebook 01 ', 'manufacturer' => 'Contoso', 'model' => 'Model 01',
            'userDisplayName' => 'Muster Person', 'wiFiMacAddress' => 'aabbcc112233']]);

        app(Inventory::class)->sync();

        $asset = Asset::sole();
        $this->assertSame('Notebook 01', $asset->name);
        $this->assertSame('Notebook 01', $asset->network_name);
        $this->assertSame('Contoso', $asset->manufacturer);
        $this->assertSame('Model 01', $asset->model);
        $this->assertSame('SN-NEW', $asset->serial_number);
        $this->assertSame('Muster Person', $asset->assigned_to);
        $this->assertSame('AA:BB:CC:11:22:33', $asset->mac_address_wlan);
        $this->assertNull($asset->windows_product_key);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'intune', 'event' => 'imported', 'subject_id' => $asset->id]);
    }

    public function test_missing_names_and_invalid_mac_addresses_do_not_prevent_import(): void
    {
        $this->configure();
        $this->fakeGraph([[...$this->device('UNKNOWN'), 'deviceName' => null, 'wiFiMacAddress' => 'not a MAC', 'userPrincipalName' => 'staff@example.test']]);

        app(Inventory::class)->sync();

        $asset = Asset::sole();
        $this->assertSame('Intune device 33333333', $asset->name);
        $this->assertNull($asset->serial_number);
        $this->assertNull($asset->mac_address_wlan);
        $this->assertSame('staff@example.test', $asset->assigned_to);
    }

    public function test_import_creates_a_fallback_device_type_if_the_default_types_were_removed(): void
    {
        $this->configure();
        DeviceType::query()->delete();
        $this->fakeGraph([$this->device('NEW-1')]);

        app(Inventory::class)->sync();

        $this->assertSame('other', Asset::sole()->category);
        $this->assertSame('Other', DeviceType::sole()->name);
    }

    public function test_inventory_import_does_not_start_device_workflows(): void
    {
        $this->configure();
        config(['packstub-flow.queue.enabled' => false]);
        WorkflowFactory::new()->create(['is_active' => true, 'definition' => ['nodes' => [
            ['id' => 'created', 'type' => 'trigger', 'data' => ['identifier' => RecordCreated::class, 'config' => ['model_class' => Asset::class]]],
        ], 'edges' => []]]);
        $this->fakeGraph([$this->device('NEW-1')]);

        app(Inventory::class)->sync();

        $this->assertDatabaseCount('assets', 1);
        $this->assertDatabaseCount('flow_workflow_runs', 0);
        $this->assertDatabaseCount('intune_script_executions', 0);
    }
}
