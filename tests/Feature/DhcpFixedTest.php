<?php

namespace Tests\Feature;

use App\Filament\Imports\IpAddressImporter;
use App\Filament\Resources\IpAddresses\Pages\CreateIpAddress;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\IpAddresses\Pages\ViewIpAddress;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RomanSulzhyk\FilamentImport\Importing\ImportRunner;
use RomanSulzhyk\FilamentImport\Reading\ReaderFactory;
use Tests\TestCase;

class DhcpFixedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    public function test_dhcp_fixed_suggests_and_saves_a_free_address_from_the_shared_dhcp_pool(): void
    {
        $this->loginAdministrator();
        $subnet = $this->configuredSubnet();
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.51', 'allocation_type' => 'dhcp']);

        Livewire::test(CreateIpAddress::class)->set('data.subnet_id', $subnet->id)->set('data.asset_id', Asset::factory()->create()->id)->set('data.allocation_type', 'dhcp_fixed')
            ->assertSet('data.address', '192.0.2.52')->assertDontSee('No allocation range is configured for')
            ->call('create')->assertHasNoFormErrors();

        $ip = IpAddress::query()->where('address', '192.0.2.52')->sole();
        $this->assertSame('dhcp_fixed', $ip->allocation_type);
        $this->assertSame('192.0.2.53', $subnet->nextAvailableAddress('dhcp'));
        $this->assertSame('192.0.2.53', $subnet->nextAvailableAddress('dhcp_fixed'));
        Livewire::test(ViewIpAddress::class, ['record' => $ip->id])->assertSee('DHCP Fixed');
        Livewire::test(ListIpAddresses::class)->filterTable('allocation_type', 'dhcp_fixed')->assertCanSeeTableRecords([$ip]);
    }

    public function test_dhcp_fixed_can_be_saved_in_a_static_range_but_not_outside_every_range(): void
    {
        $this->loginAdministrator();
        $subnet = $this->configuredSubnet();
        $create = fn (string $address) => Livewire::test(CreateIpAddress::class)->set('data.subnet_id', $subnet->id)->set('data.asset_id', Asset::factory()->create()->id)
            ->set('data.allocation_type', 'dhcp_fixed')->set('data.address', $address)->call('create');

        $create('192.0.2.1')->assertHasNoFormErrors();
        $create('192.0.2.200')->assertHasFormErrors(['address'])->assertSee('The IP address is not in any allocation range of the selected subnet.');

        $this->assertSame(['192.0.2.1'], IpAddress::query()->pluck('address')->all());
        $this->assertSame('dhcp_fixed', IpAddress::query()->sole()->allocation_type);
    }

    public function test_dhcp_fixed_suggestions_fall_back_to_static_ranges_when_there_is_no_dhcp_pool(): void
    {
        $subnet = Subnet::factory()->withAllocationRanges([['type' => 'static', 'start' => '.10', 'end' => '.20']])->create(['cidr' => '192.0.2.0/24']);
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.10', 'allocation_type' => 'static']);

        $this->assertSame('192.0.2.11', $subnet->nextAvailableAddress('dhcp_fixed'));
        $this->assertNull($subnet->nextAvailableAddress('dhcp'));
    }

    public function test_moving_a_static_range_keeps_fixed_reservations_that_still_lie_in_any_range(): void
    {
        $subnet = $this->configuredSubnet();
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.51', 'allocation_type' => 'dhcp_fixed']);

        $subnet->update(['allocation_ranges' => [['type' => 'static', 'start' => '.1', 'end' => '.60'], ['type' => 'dhcp', 'start' => '.61', 'end' => '.100']]]);

        $this->assertSame('192.0.2.60', $subnet->fresh()->allocation_ranges[0]['end']);
    }

    public function test_changing_the_dhcp_pool_cannot_strand_fixed_reservations(): void
    {
        $subnet = $this->configuredSubnet();
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.51', 'allocation_type' => 'dhcp_fixed']);

        try {
            $subnet->update(['allocation_ranges' => [['type' => 'dhcp', 'start' => '.52', 'end' => '.100']]]);
            $this->fail('DHCP reservation was stranded');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('192.0.2.51 (DHCP Fixed)', $exception->errors()['allocation_ranges'][0]);
        }

        $this->assertSame('192.0.2.51', $subnet->fresh()->allocation_ranges[1]['start']);
    }

    public function test_spreadsheet_editor_accepts_dhcp_fixed_and_rejects_an_incompatible_type(): void
    {
        $this->loginAdministrator();
        $subnet = $this->configuredSubnet();
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.51']);
        $key = (string) $ip->id;
        $page = Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true);

        $page->call('saveSpreadsheetGrid', [$key => ['allocation_type' => 'dhcp_fixed']])->assertReturned([
            'saved' => [$key], 'errors' => [], 'values' => [$key => ['allocation_type' => 'dhcp_fixed']],
        ]);
        $this->assertSame('dhcp_fixed', $ip->fresh()->allocation_type);
        $page->call('saveSpreadsheetGrid', [$key => ['allocation_type' => 'static']])->assertReturned([
            'saved' => [], 'errors' => [$key => ['*' => ['The IP address is not in any Static allocation range of the selected subnet.']]], 'values' => [],
        ]);
        $this->assertSame('dhcp_fixed', $ip->fresh()->allocation_type);
    }

    public function test_import_understands_dhcp_fixed_labels_and_still_validates_the_pool(): void
    {
        $user = $this->loginAdministrator();
        $subnet = $this->configuredSubnet();
        $path = tempnam(sys_get_temp_dir(), 'dhcp-fixed-');
        try {
            file_put_contents($path, "IP-Adresse,Vergabetyp\n192.0.2.51,DHCP Fixed\n192.0.2.52,dhcp_fixed\n192.0.2.200,DHCP Fixed\n");

            $result = (new ImportRunner(ReaderFactory::make($path, 'ips.csv'), IpAddressImporter::class,
                ['address' => 'IP-Adresse', 'allocation_type' => 'Vergabetyp'], ['subnet_id' => $subnet->id], syncRowLimit: 2000,
            ))->run(['user_id' => $user->id, 'file_name' => 'ips.csv']);

            $this->assertSame(2, $result->created);
            $this->assertSame(1, $result->failed());
            $this->assertSame(2, IpAddress::query()->where('allocation_type', 'dhcp_fixed')->count());
            $this->assertDatabaseMissing('ip_addresses', ['address' => '192.0.2.200']);
        } finally {
            unlink($path);
        }
    }

    private function configuredSubnet(): Subnet
    {
        return Subnet::factory()->withAllocationRanges([
            ['type' => 'static', 'start' => '.1', 'end' => '.50'], ['type' => 'dhcp', 'start' => '.51', 'end' => '.100'],
        ])->create(['cidr' => '192.0.2.0/24']);
    }

    private function loginAdministrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }
}
