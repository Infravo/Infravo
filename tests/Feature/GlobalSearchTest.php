<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Livewire\GlobalSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function administrator(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);

        return $admin;
    }

    /** @return array<string, list<string>> group label => result titles */
    private function search(string $query): array
    {
        $results = Livewire::test(GlobalSearch::class)->set('search', $query)->instance()->getResults();

        return collect($results?->getCategories() ?? [])->map(fn ($items): array => collect($items)->map(fn ($result): string => (string) $result->title)->values()->all())->all();
    }

    public function test_ip_addresses_are_found_by_address_hostname_function_mac_and_device_with_their_subnet_as_detail(): void
    {
        $this->administrator();
        $subnet = Subnet::factory()->create(['name' => 'Production', 'cidr' => '172.16.200.0/24']);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '172.16.200.11', 'hostname' => 'ocpd-server', 'function' => 'Data export bridge', 'mac_address' => '02:00:00:00:00:11']);

        foreach (['172.16.200', 'ocpd', 'export bridge', '02:00:00:00:00:11'] as $query) {
            $this->assertContains('172.16.200.11', $this->search($query)['IP addresses'] ?? [], $query);
        }

        $results = Livewire::test(GlobalSearch::class)->set('search', 'ocpd')->instance()->getResults();
        $this->assertSame(['Subnet' => 'Production (172.16.200.0/24)', 'Device' => 'ocpd-server'], collect($results->getCategories()['IP addresses'])->first()->details);
        $this->assertNotNull($ip);
    }

    public function test_devices_subnets_and_suppliers_are_found_by_more_than_their_name(): void
    {
        $this->administrator();
        Asset::factory()->create(['name' => 'Laptop Anna', 'serial_number' => 'SN-998877', 'network_name' => 'nb-anna']);
        Subnet::factory()->create(['name' => 'Server LAN', 'cidr' => '10.30.0.0/16', 'vlan_id' => 1001, 'vlan_name' => 'SERVER VLAN']);

        $this->assertContains('Laptop Anna', $this->search('SN-998877')['Devices'] ?? []);
        $this->assertContains('Laptop Anna', $this->search('nb-anna')['Devices'] ?? []);
        $this->assertContains('Server LAN', $this->search('10.30.0')['Subnets'] ?? []);
        $this->assertContains('Server LAN', $this->search('SERVER VLAN')['Subnets'] ?? []);
    }

    public function test_the_sidebar_opens_the_search_as_a_command_panel_and_guests_get_none(): void
    {
        $this->get('/app/login')->assertOk()->assertDontSee('ifv-command-palette', escape: false);

        $this->administrator();
        $html = $this->get('/app')->assertOk()->getContent();

        $this->assertStringContainsString('ifv-search-trigger', $html);
        $this->assertSame(1, substr_count($html, 'class="ifv-command-palette"'));
        $this->assertSame(1, substr_count($html, 'wire:name="Filament\\Livewire\\GlobalSearch"') + substr_count($html, 'wire:name="filament.livewire.global-search"'));
        $this->assertStringContainsString('open-command-palette', $html);
    }

    public function test_results_respect_the_permission_to_see_the_resource(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('ViewAny:Asset', 'web'));
        $this->actingAs($user);
        $subnet = Subnet::factory()->create(['cidr' => '172.16.200.0/24']);
        IpAddress::factory()->for($subnet)->create(['address' => '172.16.200.11', 'hostname' => 'hidden-host']);

        $this->assertArrayNotHasKey('IP addresses', $this->search('hidden-host'));
    }
}
