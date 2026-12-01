<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\IpAddresses\Pages\CreateIpAddress;
use App\Filament\Resources\IpAddresses\Pages\EditIpAddress;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class IpDeviceLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
    }

    public function test_a_device_is_required_and_is_linked_when_the_address_is_created(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $asset = Asset::factory()->create(['category' => 'client']);
        $data = ['subnet_id' => $subnet->id, 'address' => '192.0.2.10', 'status' => 'assigned'];

        Livewire::test(CreateIpAddress::class)->fillForm($data)->call('create')->assertHasFormErrors(['asset_id' => 'required']);
        $this->assertDatabaseCount('ip_addresses', 0);

        Livewire::test(CreateIpAddress::class)->fillForm([...$data, 'asset_id' => $asset->id])->call('create')->assertHasNoFormErrors();
        $this->assertSame(IpAddress::sole()->id, $asset->fresh()->ip_address_id);
    }

    public function test_a_host_outside_the_inventory_can_be_recorded_with_a_hostname_instead_of_a_device(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);

        Livewire::test(CreateIpAddress::class)->fillForm(['subnet_id' => $subnet->id, 'address' => '192.0.2.20', 'status' => 'assigned', 'hostname' => 'plc-line-3', 'function' => 'Line controller'])
            ->call('create')->assertHasNoFormErrors();

        $ip = IpAddress::sole();
        $this->assertSame(['plc-line-3', 'Line controller'], [$ip->hostname, $ip->function]);
        $this->assertNull($ip->asset);
    }

    public function test_only_free_devices_with_a_type_allowed_by_the_subnet_are_offered(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24', 'device_type_codes' => ['server']]);
        $server = Asset::factory()->create(['category' => 'server', 'name' => 'Server frei']);
        $client = Asset::factory()->create(['category' => 'client', 'name' => 'Client falsch']);
        $taken = Asset::factory()->create(['category' => 'server', 'name' => 'Server belegt', 'ip_address_id' => IpAddress::factory()->create()->id]);

        Livewire::test(CreateIpAddress::class)->fillForm(['subnet_id' => $subnet->id])
            ->assertFormFieldExists('asset_id', function ($field) use ($server, $client, $taken): bool {
                $options = $field->getOptions();
                $this->assertArrayHasKey($server->id, $options);
                $this->assertArrayNotHasKey($client->id, $options);
                $this->assertArrayNotHasKey($taken->id, $options);

                return true;
            });
    }

    public function test_changing_the_device_releases_the_previous_one(): void
    {
        $ip = IpAddress::factory()->create();
        $old = Asset::factory()->create(['ip_address_id' => $ip->id]);
        $new = Asset::factory()->create();

        Livewire::test(EditIpAddress::class, ['record' => $ip->id])->assertFormSet(['asset_id' => $old->id])
            ->fillForm(['asset_id' => $new->id])->call('save')->assertHasNoFormErrors();

        $this->assertNull($old->fresh()->ip_address_id);
        $this->assertSame($ip->id, $new->fresh()->ip_address_id);
    }

    public function test_the_table_links_the_device_column_to_the_device(): void
    {
        $ip = IpAddress::factory()->create();
        $asset = Asset::factory()->create(['name' => 'Router Keller', 'ip_address_id' => $ip->id]);

        Livewire::test(ListIpAddresses::class)->assertCanSeeTableRecords([$ip])
            ->assertTableColumnStateSet('asset.name', 'Router Keller', $ip)
            ->assertSeeHtml(AssetResource::getUrl('view', ['record' => $asset]))
            ->searchTable('Router')->assertCanSeeTableRecords([$ip]);
    }
}
