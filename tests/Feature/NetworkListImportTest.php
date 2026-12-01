<?php

namespace Tests\Feature;

use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\Subnets\Pages\ListSubnets;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class NetworkListImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function administrator(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);

        return $admin;
    }

    /** @param list<list<mixed>> $rows */
    private function xlsx(array $rows, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'infravo-network-import-');
        $this->files[] = $path;
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
    }

    /** Laid out like a typical network list: a title, a blank row, then the table with derived columns. */
    private function subnetList(): UploadedFile
    {
        $header = ['IP Subnetz', 'Subnet Mask', 'IP Netz von', 'IP Netz bis', 'Subnet ID', 'Broadcast Address', 'Beschreibung', 'IP Adresszuweisung', 'Port', 'Interface', 'VLAN', 'VLAN Beschreibung'];

        return $this->xlsx([
            ['Interne IP Netze und Adressbereiche'],
            [],
            $header,
            ['', '', '', '', '', '', 'Standleitung Telekom', '', 'eth1', 'WAN', 7, 'WAN VLAN'],
            ['87.130.3.0/29', '255.255.255.248', '87.130.3.1', '87.130.3.6', '', '87.130.3.7', 'Checkpoint Management VLAN', 'Static', 'MGMT', '', 10, 'CPMGMT VLAN'],
            ['172.29.0.0/16', '255.255.0.0', '172.29.0.1', '172.29.255.254', '172.29.0.0', '172.29.255.255', 'Management LAN - Firewall, Switches', 'DHCP / Static', 'bond0', 'MGMT', 1000, 'MGMT VLAN'],
            ['192.168.71.0/24', '255.255.255.0', '192.168.71.1', '192.168.71.254', '192.168.70.0', '192.168.70.255', 'EOL Prüfanlagen Interner IP Bereich', 'Static', 'NIC2', '', '-', 'Reines EOL Schrank Netz'],
            ['192.168.10.0', '255.255.255.0', '', '', '', '', 'Gaeste LAN', 'DHCP', 'eth3', 'GUEST', 2001, 'GUEST VLAN'],
        ], 'subnets.xlsx');
    }

    public function test_subnets_are_imported_from_a_titled_network_list_with_the_suggested_mapping(): void
    {
        $this->administrator();

        $component = Livewire::test(ListSubnets::class)->mountAction('importSubnets')->fillForm(['file' => $this->subnetList()]);
        $map = $component->instance()->mountedActions[0]['data']['columnMap'];
        $this->assertSame([
            'cidr' => 'IP Subnetz', 'subnet_mask' => 'Subnet Mask', 'name' => 'Beschreibung', 'assignment' => 'IP Adresszuweisung',
            'port' => 'Port', 'interface' => 'Interface', 'vlan_id' => 'VLAN', 'vlan_name' => 'VLAN Beschreibung',
        ], array_filter($map));
        $component->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(4, Subnet::query()->count());
        $management = Subnet::query()->where('cidr', '172.29.0.0/16')->sole();
        $this->assertSame('Management LAN - Firewall, Switches', $management->name);
        $this->assertSame('mixed', $management->assignment);
        $this->assertSame(['bond0', 'MGMT', 1000, 'MGMT VLAN'], [$management->port, $management->interface, $management->vlan_id, $management->vlan_name]);
        $this->assertDatabaseHas('subnets', ['cidr' => '87.130.3.0/29', 'assignment' => 'static', 'port' => 'MGMT', 'interface' => null, 'vlan_id' => 10]);
        $this->assertDatabaseHas('subnets', ['cidr' => '192.168.71.0/24', 'vlan_id' => null, 'vlan_name' => 'Reines EOL Schrank Netz']);
        $this->assertDatabaseHas('subnets', ['cidr' => '192.168.10.0/24', 'name' => 'Gaeste LAN', 'assignment' => 'dhcp', 'vlan_id' => 2001]);
    }

    public function test_importing_the_same_list_again_updates_the_subnets_instead_of_duplicating_them(): void
    {
        $this->administrator();
        $existing = Subnet::factory()->create(['cidr' => '172.29.0.0/16', 'name' => 'Old name', 'location' => 'Hall 1']);

        Livewire::test(ListSubnets::class)->mountAction('importSubnets')->fillForm(['file' => $this->subnetList()])->callMountedAction();
        Livewire::test(ListSubnets::class)->mountAction('importSubnets')->fillForm(['file' => $this->subnetList()])->callMountedAction();

        $this->assertSame(4, Subnet::query()->count());
        $existing->refresh();
        $this->assertSame('Management LAN - Firewall, Switches', $existing->name);
        $this->assertSame('Hall 1', $existing->location);
        $this->assertSame(1000, $existing->vlan_id);
    }

    public function test_invalid_subnet_values_fail_per_row_without_stopping_the_import(): void
    {
        $this->administrator();
        $file = $this->xlsx([
            ['Subnet', 'Name', 'VLAN', 'IP Adresszuweisung'],
            ['10.1.0.0/24', 'Valid', 20, 'DHCP'],
            ['10.2.0.0/24', 'VLAN too high', 5000, ''],
            ['10.3.0.0', 'No prefix and no mask', '', ''],
            ['10.4.0.0/24', 'Unknown assignment', '', 'sometimes'],
        ], 'subnets.xlsx');

        Livewire::test(ListSubnets::class)->mountAction('importSubnets')->fillForm(['file' => $file])->callMountedAction();

        $this->assertSame(['10.1.0.0/24'], Subnet::query()->pluck('cidr')->all());
    }

    public function test_static_ip_addresses_are_assigned_to_the_most_specific_subnet_and_address_only_rows_are_skipped(): void
    {
        $this->administrator();
        $wide = Subnet::factory()->create(['cidr' => '172.16.0.0/16', 'name' => 'Wide']);
        $machines = Subnet::factory()->create(['cidr' => '172.16.200.0/24', 'name' => 'Welding machine']);
        $file = $this->xlsx([
            ['IP Adresse', 'Hostname', 'MAC Adresse', 'Funktion', 'Bezeichnung'],
            ['172.16.200.1', '', '', '', ''],
            ['172.16.200.2', '', '', '', ''],
            ['172.16.200.10', 'PC', '', 'Brücke zwischen den Netzen und Datenexport', ''],
            ['172.16.200.11', 'OCPD Server', '02-00-00-00-00-11', '', 'Rack 2'],
            ['172.16.5.5', 'printer', '', '', ''],
            ['10.9.9.9', 'nowhere', '', '', ''],
        ], 'static-ips.xlsx');

        $component = Livewire::test(ListIpAddresses::class)->mountAction('importIpAddresses')->fillForm(['file' => $file]);
        $this->assertSame([
            'address' => 'IP Adresse', 'mac_address' => 'MAC Adresse', 'hostname' => 'Hostname', 'function' => 'Funktion', 'note' => 'Bezeichnung',
        ], array_filter($component->instance()->mountedActions[0]['data']['columnMap']));
        $component->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(3, IpAddress::query()->count());
        $pc = IpAddress::query()->where('address', '172.16.200.10')->sole();
        $this->assertSame([$machines->id, 'PC', 'Brücke zwischen den Netzen und Datenexport', 'static', 'assigned'], [$pc->subnet_id, $pc->hostname, $pc->function, $pc->allocation_type, $pc->status]);
        $this->assertDatabaseHas('ip_addresses', ['address' => '172.16.200.11', 'hostname' => 'OCPD Server', 'mac_address' => '02:00:00:00:00:11', 'note' => 'Rack 2']);
        $this->assertDatabaseHas('ip_addresses', ['address' => '172.16.5.5', 'subnet_id' => $wide->id]);
        $this->assertDatabaseMissing('ip_addresses', ['address' => '10.9.9.9']);
    }

    public function test_address_only_rows_can_be_imported_when_skipping_is_switched_off(): void
    {
        $this->administrator();
        Subnet::factory()->create(['cidr' => '172.16.200.0/24']);
        $file = $this->xlsx([['IP Adresse', 'Hostname'], ['172.16.200.1', ''], ['172.16.200.2', 'switch']], 'ips.xlsx');

        Livewire::test(ListIpAddresses::class)->mountAction('importIpAddresses')->fillForm(['file' => $file])
            ->fillForm(['skip_address_only' => false, 'default_allocation_type' => null])->callMountedAction();

        $this->assertDatabaseHas('ip_addresses', ['address' => '172.16.200.1', 'status' => 'available', 'allocation_type' => null]);
        $this->assertDatabaseHas('ip_addresses', ['address' => '172.16.200.2', 'status' => 'assigned', 'allocation_type' => null]);
    }

    public function test_vlan_and_interface_values_have_their_own_columns_and_rarely_used_ones_start_hidden(): void
    {
        $this->administrator();
        Subnet::factory()->create(['cidr' => '10.1.0.0/24', 'vlan_id' => 20, 'vlan_name' => 'Server VLAN', 'interface' => 'SERVER', 'port' => 'bond0']);

        Livewire::test(ListSubnets::class)
            ->assertCanRenderTableColumn('vlan_id')->assertCanRenderTableColumn('vlan_name')->assertCanRenderTableColumn('interface')
            ->assertCanNotRenderTableColumn('port')->assertCanNotRenderTableColumn('family')->assertCanNotRenderTableColumn('location')
            ->assertTableColumnExists('port')->assertTableColumnExists('location');
    }

    public function test_every_subnet_column_except_the_name_can_be_hidden(): void
    {
        $this->administrator();

        $columns = Livewire::test(ListSubnets::class)->instance()->getTable()->getColumns();

        $this->assertSame(['name'], array_values(array_map(fn ($column): string => $column->getName(), array_filter($columns, fn ($column): bool => ! $column->isToggleable()))));
    }

    public function test_the_subnet_import_needs_its_own_permission(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Subnet', 'View:Subnet', 'Create:Subnet', 'Update:Subnet'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);

        Livewire::test(ListSubnets::class)->assertActionHidden('importSubnets');

        $user->givePermissionTo(Permission::findOrCreate('Import:Subnet', 'web'));
        Livewire::test(ListSubnets::class)->assertActionVisible('importSubnets');
    }
}
