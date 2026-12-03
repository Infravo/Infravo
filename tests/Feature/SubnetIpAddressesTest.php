<?php

namespace Tests\Feature;

use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\Subnets\Pages\ViewSubnet;
use App\Filament\Resources\Subnets\RelationManagers\IpAddressesRelationManager;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SubnetIpAddressesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    /** @param list<string> $permissions */
    private function login(array $permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);

        return $user;
    }

    public function test_the_subnet_page_lists_only_its_own_addresses_and_they_can_be_searched(): void
    {
        $this->login(['ViewAny:Subnet', 'View:Subnet', 'ViewAny:IpAddress', 'View:IpAddress']);
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $printer = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.10', 'hostname' => 'printer-hall-2']);
        $device = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.11']);
        Asset::factory()->create(['name' => 'Laptop Anna', 'ip_address_id' => $device->id]);
        $elsewhere = IpAddress::factory()->for(Subnet::factory()->create(['cidr' => '198.51.100.0/24']))->create(['address' => '198.51.100.10', 'hostname' => 'printer-office']);

        $table = Livewire::test(IpAddressesRelationManager::class, ['ownerRecord' => $subnet, 'pageClass' => ViewSubnet::class])
            ->assertCanSeeTableRecords([$printer, $device])->assertCanNotSeeTableRecords([$elsewhere])
            ->assertTableColumnHidden('subnet.name')->assertTableFilterHidden('subnet')
            ->searchTable('printer')->assertCanSeeTableRecords([$printer])->assertCanNotSeeTableRecords([$device, $elsewhere])
            ->searchTable('Laptop Anna')->assertCanSeeTableRecords([$device])->assertCanNotSeeTableRecords([$printer])
            ->searchTable('192.0.2.11')->assertCanSeeTableRecords([$device])->assertCanNotSeeTableRecords([$printer]);

        $table->assertActionHidden(TestAction::make('create')->table())
            ->assertActionHidden(TestAction::make('edit')->table($printer))->assertActionHidden(TestAction::make('delete')->table($printer))
            ->assertTableBulkActionHidden('delete');
        Livewire::test(ViewSubnet::class, ['record' => $subnet->id])->assertSeeLivewire(IpAddressesRelationManager::class);
    }

    public function test_addresses_can_be_created_edited_and_deleted_on_the_subnet_page(): void
    {
        $this->login(['ViewAny:Subnet', 'View:Subnet', 'ViewAny:IpAddress', 'View:IpAddress', 'Create:IpAddress', 'Update:IpAddress', 'Delete:IpAddress']);
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24', 'allocation_ranges' => [
            ['type' => 'static', 'start' => '192.0.2.1', 'end' => '192.0.2.99'], ['type' => 'dhcp', 'start' => '192.0.2.100', 'end' => '192.0.2.200'],
        ]]);
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1', 'allocation_type' => 'static']);
        $manager = fn () => Livewire::test(IpAddressesRelationManager::class, ['ownerRecord' => $subnet, 'pageClass' => ViewSubnet::class]);

        $manager()->mountAction(TestAction::make('create')->table())
            ->assertSchemaStateSet(['subnet_id' => $subnet->id, 'allocation_type' => 'static', 'status' => 'available', 'address' => '192.0.2.2'], 'mountedActionSchema0')
            ->setActionData(['hostname' => 'printer-hall-2'])->callMountedAction(['another' => true])->assertHasNoActionErrors()
            ->assertSchemaStateSet(['subnet_id' => $subnet->id, 'allocation_type' => 'static', 'status' => 'available', 'address' => '192.0.2.3', 'hostname' => null], 'mountedActionSchema0');
        $created = IpAddress::query()->where('address', '192.0.2.2')->firstOrFail();
        $this->assertSame([$subnet->id, 'printer-hall-2', 'static'], [$created->subnet_id, $created->hostname, $created->allocation_type]);

        $manager()->callAction(TestAction::make('edit')->table($created), data: ['address' => '192.0.2.150'])
            ->assertHasActionErrors(['address']);
        $this->assertSame('192.0.2.2', $created->fresh()->address);
        $manager()->callAction(TestAction::make('edit')->table($created), data: ['hostname' => 'printer-hall-3', 'status' => 'reserved'])
            ->assertHasNoActionErrors();
        $this->assertSame(['printer-hall-3', 'reserved'], [$created->fresh()->hostname, $created->fresh()->status]);

        $manager()->callAction(TestAction::make('delete')->table($created))->assertHasNoActionErrors();
        $this->assertModelMissing($created);
    }

    public function test_deleting_an_address_that_is_assigned_to_a_device_is_refused_on_the_subnet_page(): void
    {
        $this->login(['ViewAny:Subnet', 'View:Subnet', 'ViewAny:IpAddress', 'View:IpAddress', 'Delete:IpAddress']);
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $assigned = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.10']);
        $free = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.11']);
        Asset::factory()->create(['ip_address_id' => $assigned->id]);
        $manager = fn () => Livewire::test(IpAddressesRelationManager::class, ['ownerRecord' => $subnet, 'pageClass' => ViewSubnet::class]);

        $manager()->assertActionHidden(TestAction::make('create')->table())
            ->callAction(TestAction::make('delete')->table($assigned))
            ->assertNotified('This IP address is still assigned to an inventory device. Remove the assignment first.');
        $this->assertModelExists($assigned);

        $manager()->callTableBulkAction('delete', [$assigned, $free]);
        $this->assertModelExists($assigned);
        $this->assertModelMissing($free);
    }

    public function test_the_table_needs_the_permission_to_see_ip_addresses(): void
    {
        $this->login(['ViewAny:Subnet', 'View:Subnet']);
        $subnet = Subnet::factory()->create();

        $this->assertFalse(IpAddressesRelationManager::canViewForRecord($subnet, ViewSubnet::class));
    }

    public function test_the_header_link_opens_the_subnet_tab_of_the_ip_address_list(): void
    {
        $this->login(['ViewAny:Subnet', 'View:Subnet', 'ViewAny:IpAddress', 'View:IpAddress']);
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $inside = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.10']);
        $outside = IpAddress::factory()->for(Subnet::factory()->create(['cidr' => '198.51.100.0/24']))->create(['address' => '198.51.100.10']);

        $url = Livewire::test(ViewSubnet::class, ['record' => $subnet->id])->instance()->getAction('addresses')->getUrl();
        $this->assertSame(IpAddressResource::getUrl('index', ['tab' => 'subnet-'.$subnet->id]), $url);
        Livewire::withQueryParams(['tab' => 'subnet-'.$subnet->id])->test(ListIpAddresses::class)
            ->assertCanSeeTableRecords([$inside])->assertCanNotSeeTableRecords([$outside]);
    }
}
