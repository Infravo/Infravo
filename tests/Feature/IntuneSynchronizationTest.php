<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Jobs\SyncIntuneDevices;
use App\Models\ApplicationSetting;
use App\Models\Asset;
use App\Models\IntuneDevice;
use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\User;
use App\Services\Intune\Inventory;
use Database\Factories\WorkflowFactory;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Packstub\Flow\Engine\Runner;
use Packstub\Flow\Nodes\Actions\CreateRecord;
use Packstub\Flow\Nodes\Triggers\Manual;
use Packstub\Flow\Nodes\Triggers\RecordUpdated;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class IntuneSynchronizationTest extends TestCase
{
    use RefreshDatabase;

    private const string TENANT = '11111111-1111-4111-8111-111111111111';

    private function configure(int $interval = 60): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        app(ApplicationSettings::class)->save($user, ['intune_enabled' => true, 'intune_tenant_id' => self::TENANT,
            'intune_client_id' => '22222222-2222-4222-8222-222222222222', 'intune_client_secret' => 'synthetic-secret',
            'intune_sync_interval_minutes' => $interval], 0);

        return $user;
    }

    private function device(array $changes = []): array
    {
        return [...['id' => '33333333-3333-4333-8333-333333333333', 'serialNumber' => 'SN-ONE', 'deviceName' => 'CLIENT-OLD',
            'manufacturer' => 'Contoso', 'model' => 'Modell 1', 'operatingSystem' => 'Windows', 'osVersion' => '10.0.1',
            'userDisplayName' => 'Person Alt', 'wiFiMacAddress' => 'AABBCC112233'], ...$changes];
    }

    private function fakePages(array ...$pages): void
    {
        Http::preventStrayRequests();
        $responses = Http::sequence();
        foreach ($pages as $devices) {
            $responses->push(['value' => $devices]);
        }
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic-token']),
            'https://graph.microsoft.com/v1.0/deviceManagement/managedDevices*' => $responses]);
    }

    public function test_sync_links_a_known_tenant_identity_before_email_without_creating_users_or_changing_roles(): void
    {
        $this->configure();
        $employee = User::factory()->create(['email' => 'old-address@example.com']);
        $emailMatch = User::factory()->create(['email' => 'current-address@example.com']);
        SsoIdentity::factory()->for($employee)->create(['issuer' => 'https://login.microsoftonline.com/'.self::TENANT.'/v2.0',
            'provider_id' => '55555555-5555-4555-8555-555555555555']);
        $this->fakePages([$this->device(['userId' => '55555555-5555-4555-8555-555555555555', 'userPrincipalName' => $emailMatch->email])]);

        app(Inventory::class)->sync();

        $this->assertSame($employee->id, Asset::sole()->assigned_user_id);
        $this->assertSame($employee->name, Asset::sole()->assigned_to);
        $this->assertSame(1, $employee->assets()->count());
        $this->assertDatabaseCount('users', 3);
        $this->assertSame([], $employee->fresh()->getRoleNames()->all());
        $this->assertDatabaseCount('socialite_users', 1);
    }

    public function test_sync_matches_unique_email_and_updates_automatic_user_assignment_when_remote_user_changes(): void
    {
        $this->configure();
        $first = User::factory()->create(['email' => 'first@example.com']);
        $second = User::factory()->create(['email' => 'second@example.com']);
        $this->fakePages([$this->device(['userPrincipalName' => 'FIRST@example.com'])], [$this->device(['userPrincipalName' => $second->email])]);
        app(Inventory::class)->sync();
        $this->assertSame($first->id, Asset::sole()->assigned_user_id);

        app(Inventory::class)->sync();

        $this->assertSame($second->id, Asset::sole()->assigned_user_id);
        $this->assertSame($second->name, Asset::sole()->assigned_to);
    }

    public function test_sync_does_not_link_a_user_whose_email_has_a_conflicting_tenant_identity(): void
    {
        $this->configure();
        $employee = User::factory()->create();
        SsoIdentity::factory()->for($employee)->create(['issuer' => 'https://login.microsoftonline.com/99999999-9999-4999-8999-999999999999/v2.0']);
        $this->fakePages([$this->device(['userPrincipalName' => $employee->email])]);

        app(Inventory::class)->sync();

        $this->assertNull(Asset::sole()->assigned_user_id);
        $this->assertSame('Person Alt', Asset::sole()->assigned_to);
        $this->assertDatabaseCount('users', 2);
    }

    #[DataProvider('manualAssignments')]
    public function test_sync_preserves_manual_user_assignment_changes_including_clearing_them(bool $clear): void
    {
        $this->configure();
        $remoteUser = User::factory()->create();
        $localUser = User::factory()->create();
        $withoutUser = $this->device(['model' => 'Modell 2']);
        unset($withoutUser['userDisplayName']);
        $this->fakePages([$this->device(['userPrincipalName' => $remoteUser->email])], [$withoutUser],
            [$this->device(['userPrincipalName' => $remoteUser->email, 'model' => 'Modell 3'])]);
        app(Inventory::class)->sync();
        $asset = Asset::sole();
        $asset->update(['assigned_user_id' => $clear ? null : $localUser->id]);

        app(Inventory::class)->sync();
        app(Inventory::class)->sync();

        $this->assertSame($clear ? null : $localUser->id, $asset->fresh()->assigned_user_id);
        $this->assertSame($clear ? null : $localUser->name, $asset->fresh()->assigned_to);
        $this->assertSame('Modell 3', $asset->fresh()->model);
    }

    public static function manualAssignments(): array
    {
        return ['another user' => [false], 'cleared assignment' => [true]];
    }

    public function test_admin_can_save_the_sync_interval_in_intune_settings(): void
    {
        $this->configure();

        Livewire::withQueryParams(['section' => 'intune'])->test(Settings::class)->fillForm(['intune_sync_interval_minutes' => 15])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(15, ApplicationSetting::sole()->values['intune_sync_interval_minutes']);
    }

    #[DataProvider('invalidIntervals')]
    public function test_unsupported_intervals_are_rejected(int $interval): void
    {
        $admin = $this->configure();
        $this->expectException(ValidationException::class);

        try {
            app(ApplicationSettings::class)->save($admin, ['intune_sync_interval_minutes' => $interval], 1);
        } finally {
            $this->assertSame(60, ApplicationSetting::sole()->values['intune_sync_interval_minutes']);
        }
    }

    public static function invalidIntervals(): array
    {
        return [[0], [7], [10080]];
    }

    public function test_scheduler_dispatches_after_the_interval_even_between_full_hours(): void
    {
        $this->configure(15);
        $this->travelTo(Carbon::parse('2026-10-25T10:07:00+01:00'));
        Cache::put('intune:sync-job:'.self::TENANT, ['status' => 'completed', 'at' => now()->subMinutes(14)->toIso8601String()]);
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => $event->description === SyncIntuneDevices::class);
        $this->assertNotNull($event);
        $this->assertTrue($event->isDue($this->app));
        $this->assertFalse($event->filtersPass($this->app));
        Queue::fake();

        $this->travel(1)->minutes();
        $this->assertTrue($event->filtersPass($this->app));
        $event->run($this->app);

        Queue::assertPushed(SyncIntuneDevices::class, 1);
    }

    public function test_failed_sync_becomes_due_again_and_disabled_integration_never_runs(): void
    {
        $admin = $this->configure(5);
        $this->freezeTime();
        Cache::put('intune:sync-job:'.self::TENANT, ['status' => 'failed', 'at' => now()->toIso8601String()]);
        $this->assertFalse(SyncIntuneDevices::isDueForScheduledSync());

        $this->travel(5)->minutes();
        $this->assertTrue(SyncIntuneDevices::isDueForScheduledSync());
        app(ApplicationSettings::class)->save($admin, ['intune_enabled' => false], 1);

        $this->assertFalse(SyncIntuneDevices::isDueForScheduledSync());
    }

    public function test_repeated_sync_updates_imported_hardware_and_imports_new_devices_without_duplicates(): void
    {
        $this->configure();
        $old = $this->device();
        $changed = $this->device(['deviceName' => 'CLIENT-NEW', 'model' => 'Modell 2', 'userDisplayName' => 'Person Neu', 'wiFiMacAddress' => 'DDEEFF445566', 'osVersion' => '10.0.2']);
        $new = $this->device(['id' => '44444444-4444-4444-8444-444444444444', 'serialNumber' => 'SN-TWO']);
        $this->fakePages([$old], [$changed, $new]);
        app(Inventory::class)->sync();
        $asset = Asset::sole();
        $tag = $asset->asset_tag;
        $asset->update(['note' => 'Eigene Notiz', 'department' => 'IT', 'purchase_cost_cents' => 12345]);

        $result = app(Inventory::class)->sync();

        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertDatabaseCount('assets', 2);
        $this->assertSame('CLIENT-NEW', $asset->fresh()->name);
        $this->assertSame('Modell 2', $asset->fresh()->model);
        $this->assertSame('Person Neu', $asset->fresh()->assigned_to);
        $this->assertSame('DD:EE:FF:44:55:66', $asset->fresh()->mac_address_wlan);
        $this->assertSame('10.0.2', $asset->fresh()->intuneDevice->data['osVersion']);
        $this->assertSame($tag, $asset->fresh()->asset_tag);
        $this->assertSame('Eigene Notiz', $asset->fresh()->note);
        $this->assertSame('IT', $asset->fresh()->department);
        $this->assertSame(12345, $asset->fresh()->purchase_cost_cents);
        $this->assertSame('intune', $asset->fresh()->creation_source);
    }

    public function test_devices_in_use_are_out_of_sync_after_30_days_without_a_check_in_and_in_use_again_after_the_next_one(): void
    {
        $this->configure();
        $stale = now()->subDays(31)->toIso8601ZuluString();
        $stock = $this->device(['id' => '44444444-4444-4444-8444-444444444444', 'serialNumber' => 'SN-TWO', 'lastSyncDateTime' => $stale]);
        $this->fakePages([$this->device(['lastSyncDateTime' => $stale]), $stock],
            [$this->device(['lastSyncDateTime' => now()->subDay()->toIso8601ZuluString()]), $stock], [$stock]);

        app(Inventory::class)->sync();

        $asset = Asset::where('serial_number', 'SN-ONE')->sole();
        $inStock = Asset::where('serial_number', 'SN-TWO')->sole();
        $this->assertSame('out_of_sync', $asset->status);
        $this->assertSame('out_of_sync', $inStock->status);
        $inStock->update(['status' => 'in_stock']);

        app(Inventory::class)->sync();

        $this->assertSame('in_use', $asset->fresh()->status);
        $this->assertSame('in_stock', $inStock->fresh()->status);
        $this->assertTrue(Activity::forSubject($asset)->forEvent('updated')->get()->contains(fn (Activity $activity): bool => ($activity->attribute_changes['attributes']['status'] ?? null) === 'in_use'));

        $this->travel(31)->days();
        app(Inventory::class)->sync();

        $this->assertFalse($asset->fresh()->intuneDevice->is_present);
        $this->assertSame('out_of_sync', $asset->fresh()->status);
    }

    public function test_manual_overrides_are_preserved_while_other_fields_keep_updating(): void
    {
        $this->configure();
        $this->fakePages([$this->device()], [$this->device(['deviceName' => 'REMOTE-NEW', 'model' => 'Modell 2'])]);
        app(Inventory::class)->sync();
        $asset = Asset::sole();
        $asset->update(['name' => 'Mein Name']);

        app(Inventory::class)->sync();

        $this->assertSame('Mein Name', $asset->fresh()->name);
        $this->assertSame('Modell 2', $asset->fresh()->model);
        $this->assertArrayNotHasKey('name', $asset->fresh()->intuneDevice->managed_asset_values);
    }

    public function test_manual_asset_keeps_its_origin_after_intune_linking_and_filled_fields_are_synchronized(): void
    {
        $this->configure();
        $asset = Asset::factory()->create(['name' => 'Eigener Name', 'serial_number' => 'SN-ONE']);
        $this->fakePages([$this->device()], [$this->device(['model' => 'Modell 2'])]);
        app(Inventory::class)->sync();

        app(Inventory::class)->sync();

        $this->assertSame('manual', $asset->fresh()->creation_source);
        $this->assertSame('Eigener Name', $asset->fresh()->name);
        $this->assertSame('Modell 2', $asset->fresh()->model);
        $this->assertSame($asset->id, IntuneDevice::sole()->asset_id);
    }

    public function test_older_intune_imports_can_update_without_existing_field_tracking(): void
    {
        $this->configure();
        $asset = Asset::factory()->create(['creation_source' => 'intune', 'name' => 'CLIENT-OLD', 'model' => 'Modell 1', 'serial_number' => 'SN-ONE']);
        IntuneDevice::factory()->create(['asset_id' => $asset->id, 'managed_device_id' => $this->device()['id'], 'data' => $this->device()]);
        $this->fakePages([$this->device(['deviceName' => 'CLIENT-NEW', 'model' => 'Modell 2'])]);

        app(Inventory::class)->sync();

        $this->assertSame('CLIENT-NEW', $asset->fresh()->name);
        $this->assertSame('Modell 2', $asset->fresh()->model);
    }

    public function test_table_displays_and_filters_the_persistent_creation_source(): void
    {
        $this->configure();
        $manual = Asset::factory()->create();
        $automatic = Asset::factory()->create(['creation_source' => 'intune']);

        Livewire::test(ListAssets::class)->assertTableColumnExists('creation_source')
            ->assertTableColumnStateSet('creation_source', 'manual', $manual)
            ->assertTableColumnStateSet('creation_source', 'intune', $automatic)
            ->filterTable('creation_source', 'intune')->assertCanSeeTableRecords([$automatic])->assertCanNotSeeTableRecords([$manual]);
    }

    public function test_persisted_creation_source_cannot_be_reclassified(): void
    {
        $asset = Asset::factory()->create();
        $this->expectException(ValidationException::class);

        try {
            $asset->forceFill(['creation_source' => 'intune'])->save();
        } finally {
            $this->assertSame('manual', $asset->fresh()->creation_source);
        }
    }

    public function test_assets_created_by_a_workflow_are_marked_as_automatic(): void
    {
        $this->configure();
        $workflow = WorkflowFactory::new()->create(['definition' => ['nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'data' => ['identifier' => Manual::class]],
            ['id' => 'create', 'type' => 'action', 'data' => ['identifier' => CreateRecord::class, 'config' => ['model_class' => Asset::class,
                'attributes' => ['asset_tag' => 'WF-TEST', 'name' => 'Workflow-Gerät']]]],
        ], 'edges' => [['source' => 'start', 'target' => 'create']]]]);

        (new Runner($workflow))->start('start');

        $this->assertSame('workflow', Asset::sole()->creation_source);
    }

    public function test_omitted_fields_keep_their_sync_tracking_and_optional_remote_values_can_be_cleared(): void
    {
        $this->configure();
        $partial = $this->device(['deviceName' => null]);
        unset($partial['model']);
        $this->fakePages([$this->device()], [$partial], [$this->device(['deviceName' => 'CLIENT-NEW', 'model' => 'Modell 2', 'userDisplayName' => null])]);
        app(Inventory::class)->sync();
        app(Inventory::class)->sync();
        $this->assertSame('CLIENT-OLD', Asset::sole()->name);
        $this->assertSame('Modell 1', Asset::sole()->model);

        app(Inventory::class)->sync();

        $this->assertSame('CLIENT-NEW', Asset::sole()->name);
        $this->assertSame('Modell 2', Asset::sole()->model);
        $this->assertNull(Asset::sole()->assigned_to);
    }

    public function test_periodic_asset_updates_do_not_trigger_device_workflows(): void
    {
        $this->configure();
        config(['packstub-flow.queue.enabled' => false]);
        $this->fakePages([$this->device()], [$this->device(['model' => 'Modell 2'])]);
        app(Inventory::class)->sync();
        WorkflowFactory::new()->create(['is_active' => true, 'definition' => ['nodes' => [
            ['id' => 'changed', 'type' => 'trigger', 'data' => ['identifier' => RecordUpdated::class, 'config' => ['model_class' => Asset::class]]],
        ], 'edges' => []]]);

        app(Inventory::class)->sync();

        $this->assertSame('Modell 2', Asset::sole()->model);
        $this->assertDatabaseCount('flow_workflow_runs', 0);
    }

    public function test_migration_recognizes_proven_intune_imports_and_marks_unproven_old_entries_as_legacy(): void
    {
        $this->configure();
        $imported = Asset::factory()->create();
        $old = Asset::factory()->create();
        activity('intune')->performedOn($imported)->event('imported')->log('Gerät importiert');
        Schema::table('intune_devices', function (Blueprint $table): void {
            $table->dropColumn('managed_asset_values');
        });
        Schema::table('assets', function (Blueprint $table): void {
            $table->dropIndex(['creation_source']);
            $table->dropColumn('creation_source');
        });

        $migration = require database_path('migrations/2026_10_25_144657_add_asset_origin_and_intune_sync_values.php');
        $migration->up();

        $this->assertSame('intune', $imported->fresh()->creation_source);
        $this->assertSame('legacy', $old->fresh()->creation_source);
    }
}
