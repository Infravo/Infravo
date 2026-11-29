<?php

namespace Tests\Feature;

use App\DeadlineReminders;
use App\Filament\Resources\ExternalServiceProviders\Pages\ViewExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\RelationManagers\SoftwareProductsRelationManager;
use App\Filament\Resources\SoftwareProducts\Pages\ListSoftwareProducts;
use App\Filament\Resources\SoftwareProducts\Pages\ViewSoftwareProduct;
use App\Filament\Resources\SoftwareProducts\RelationManagers\LicensesRelationManager;
use App\Filament\Resources\SoftwareProducts\RelationManagers\ServiceProvidersRelationManager;
use App\LicenseBalances;
use App\Models\ExternalServiceProvider;
use App\Models\IntuneDevice;
use App\Models\Role;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\User;
use App\Notifications\DeadlineReminderNotification;
use Carbon\CarbonImmutable;
use Database\Seeders\SoftwarePermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SoftwareLicensesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $this->seed(SoftwarePermissionsSeeder::class);
    }

    private function itUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole('it');
        $this->actingAs($user);

        return $user;
    }

    private function installOn(SoftwareProduct $product, int $devices, int $versionsPerDevice = 1, int $manual = 0): void
    {
        for ($device = 0; $device < $devices; $device++) {
            $intune = IntuneDevice::factory()->create();
            for ($version = 1; $version <= $versionsPerDevice; $version++) {
                SoftwareInstallation::factory()->create(['software_product_id' => $product->id, 'intune_device_id' => $intune->id, 'version' => '1.'.$version, 'source' => 'intune']);
            }
        }
        SoftwareInstallation::factory()->count($manual)->create(['software_product_id' => $product->id]);
    }

    public function test_balance_counts_devices_once_and_ignores_expired_licenses(): void
    {
        $short = SoftwareProduct::factory()->create();
        $this->installOn($short, 3, versionsPerDevice: 2, manual: 1);
        SoftwareLicense::factory()->create(['software_product_id' => $short->id, 'seats' => 3]);
        SoftwareLicense::factory()->create(['software_product_id' => $short->id, 'seats' => 50, 'valid_until' => today()->subDay()->toDateString()]);
        $unused = SoftwareProduct::factory()->create();
        $this->installOn($unused, 1);
        SoftwareLicense::factory()->create(['software_product_id' => $unused->id, 'seats' => 5]);
        $unlimited = SoftwareProduct::factory()->create();
        $this->installOn($unlimited, 4);
        SoftwareLicense::factory()->create(['software_product_id' => $unlimited->id, 'seats' => null]);
        SoftwareLicense::factory()->create(['software_product_id' => $unlimited->id, 'seats' => 2]);
        $none = SoftwareProduct::factory()->create();

        $balances = app(LicenseBalances::class);

        $this->assertSame(['licenses' => 1, 'seats' => 3, 'installed' => 4, 'difference' => -1, 'status' => 'short'], $balances->for($short->id));
        $this->assertSame(['licenses' => 1, 'seats' => 5, 'installed' => 1, 'difference' => 4, 'status' => 'unused'], $balances->for($unused->id));
        $this->assertSame(['licenses' => 2, 'seats' => null, 'installed' => 4, 'difference' => null, 'status' => 'ok'], $balances->for($unlimited->id));
        $this->assertNull($balances->for($none->id));
        $this->assertSame([$short->id], $balances->productIds('short'));
    }

    public function test_product_list_shows_the_balance_and_filters_by_license_status(): void
    {
        $this->itUser();
        $short = SoftwareProduct::factory()->create(['name' => 'Fehlbestand']);
        $this->installOn($short, 2);
        SoftwareLicense::factory()->create(['software_product_id' => $short->id, 'seats' => 1]);
        $fine = SoftwareProduct::factory()->create(['name' => 'Passend']);
        $this->installOn($fine, 1);
        SoftwareLicense::factory()->create(['software_product_id' => $fine->id, 'seats' => 1]);

        Livewire::test(ListSoftwareProducts::class)->assertSee('1 missing')->assertSee('Matching')
            ->filterTable('license_status', 'short')->assertCanSeeTableRecords([$short])->assertCanNotSeeTableRecords([$fine]);
    }

    public function test_it_role_manages_licenses_and_the_key_stays_encrypted_and_out_of_the_log(): void
    {
        $this->itUser();
        $product = SoftwareProduct::factory()->create();

        Livewire::withoutLazyLoading()->test(LicensesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewSoftwareProduct::class])
            ->callAction(TestAction::make('create')->table(), ['name' => 'Jahreslizenz', 'license_type' => 'subscription', 'seats' => 25, 'valid_until' => '2027-03-31', 'license_key' => 'AAAAA-BBBBB-CCCCC'])->assertHasNoActionErrors();

        $license = SoftwareLicense::sole();
        $this->assertSame(['Jahreslizenz', 25, 'AAAAA-BBBBB-CCCCC'], [$license->name, $license->seats, $license->license_key]);
        $this->assertStringNotContainsString('AAAAA', (string) $license->getRawOriginal('license_key'));
        $this->assertArrayNotHasKey('license_key', $license->toArray());
        $this->assertStringNotContainsString('AAAAA', Activity::forSubject($license)->get()->toJson());
    }

    public function test_pack_licenses_derive_seats_from_quantity_and_pack_size_and_keep_the_unit_price(): void
    {
        $this->itUser();
        $product = SoftwareProduct::factory()->create();

        Livewire::withoutLazyLoading()->test(LicensesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewSoftwareProduct::class])
            ->callAction(TestAction::make('create')->table(), ['name' => 'User CAL', 'license_type' => 'per_user', 'quantity' => 3, 'pack_size' => 10, 'unit_price_eur' => '149,50'])->assertHasNoActionErrors();

        $license = SoftwareLicense::sole();
        $this->assertSame([3, 10, 30, 14950, '149.50', 44850], [$license->quantity, $license->pack_size, $license->seats, $license->unit_price_cents, $license->unit_price_eur, $license->totalPriceCents()]);

        $license->update(['quantity' => 5]);
        $this->assertSame(50, $license->fresh()->seats);
    }

    public function test_required_seats_set_the_demand_even_without_installations_and_never_below_the_installed_devices(): void
    {
        $cal = SoftwareProduct::factory()->create(['required_seats' => 25]);
        SoftwareLicense::factory()->create(['software_product_id' => $cal->id, 'seats' => 30]);
        $short = SoftwareProduct::factory()->create(['required_seats' => 40]);
        SoftwareLicense::factory()->create(['software_product_id' => $short->id, 'seats' => 30]);
        $unlicensed = SoftwareProduct::factory()->create(['required_seats' => 5]);
        $installedAboveDemand = SoftwareProduct::factory()->create(['required_seats' => 2]);
        $this->installOn($installedAboveDemand, 4);
        SoftwareLicense::factory()->create(['software_product_id' => $installedAboveDemand->id, 'seats' => 4]);

        $balances = app(LicenseBalances::class);

        $this->assertSame(['licenses' => 1, 'seats' => 30, 'installed' => 0, 'difference' => 5, 'status' => 'unused'], $balances->for($cal->id));
        $this->assertSame(-10, $balances->for($short->id)['difference']);
        $this->assertSame(['licenses' => 0, 'seats' => 0, 'installed' => 0, 'difference' => -5, 'status' => 'short'], $balances->for($unlicensed->id));
        $this->assertSame('ok', $balances->for($installedAboveDemand->id)['status']);
    }

    public function test_software_can_be_linked_to_and_unlinked_from_service_providers_from_both_sides(): void
    {
        $this->itUser();
        $product = SoftwareProduct::factory()->create();
        $other = SoftwareProduct::factory()->create();
        $provider = ExternalServiceProvider::factory()->create();

        Livewire::withoutLazyLoading()->test(ServiceProvidersRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewSoftwareProduct::class])
            ->callAction(TestAction::make('attach')->table(), ['recordId' => $provider->id])->assertHasNoActionErrors();
        $this->assertTrue($product->serviceProviders()->whereKey($provider->id)->exists());

        Livewire::withoutLazyLoading()->test(SoftwareProductsRelationManager::class, ['ownerRecord' => $provider, 'pageClass' => ViewExternalServiceProvider::class])
            ->assertCanSeeTableRecords([$product])->assertCanNotSeeTableRecords([$other])
            ->callAction(TestAction::make('attach')->table(), ['recordId' => $other->id])->assertHasNoActionErrors();
        $this->assertEqualsCanonicalizing([$product->id, $other->id], $provider->softwareProducts()->pluck('software_products.id')->all());

        Livewire::withoutLazyLoading()->test(ServiceProvidersRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewSoftwareProduct::class])
            ->callAction(TestAction::make('detach')->table($provider))->assertHasNoActionErrors();
        $this->assertFalse($product->serviceProviders()->exists());
        $this->assertSame(['service_provider_attached', 'service_provider_detached'], Activity::forSubject($product)->where('event', 'like', 'service_provider_%')->orderBy('id')->pluck('event')->all());
    }

    public function test_users_without_update_rights_on_the_software_cannot_link_service_providers(): void
    {
        $user = User::factory()->create()->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(['ViewAny:SoftwareProduct', 'View:SoftwareProduct', 'ViewAny:ExternalServiceProvider', 'View:ExternalServiceProvider']);
        $this->actingAs($user);
        $product = SoftwareProduct::factory()->create();
        $provider = ExternalServiceProvider::factory()->create();

        Livewire::withoutLazyLoading()->test(ServiceProvidersRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewSoftwareProduct::class])
            ->assertActionHidden(TestAction::make('attach')->table());
        $this->assertFalse($product->serviceProviders()->exists());
    }

    public function test_expiring_licenses_are_reported_by_the_deadline_reminders(): void
    {
        Notification::fake();
        $it = $this->itUser();
        $product = SoftwareProduct::factory()->create(['name' => 'Beispiel-Tool']);
        SoftwareLicense::factory()->create(['software_product_id' => $product->id, 'name' => 'Jahreslizenz Beispiel', 'valid_until' => '2026-11-12']);
        SoftwareLicense::factory()->create(['software_product_id' => $product->id, 'name' => 'Unbefristet', 'valid_until' => null]);

        $this->assertSame(1, DeadlineReminders::run(CarbonImmutable::parse('2026-11-02')));

        Notification::assertSentTo($it, DeadlineReminderNotification::class, fn (DeadlineReminderNotification $notification): bool => $notification->items[0]['name'] === 'Jahreslizenz Beispiel'
            && $notification->items[0]['url'] === 'license' && $notification->items[0]['id'] === $product->id);
    }
}
