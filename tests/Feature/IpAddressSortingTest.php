<?php

namespace Tests\Feature;

use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\IpNetwork;
use App\Models\IpAddress;
use App\Models\Subnet;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Api\ApiTestCase;

class IpAddressSortingTest extends ApiTestCase
{
    /** @return list<IpAddress> In numeric order. */
    private function addresses(): array
    {
        $subnet = Subnet::factory()->create(['cidr' => '192.168.15.0/24', 'allocation_ranges' => []]);
        $created = [];
        foreach (['192.168.15.20', '192.168.15.2', '192.168.15.100', '192.168.15.10', '192.168.15.1'] as $address) {
            $created[$address] = IpAddress::factory()->for($subnet)->create(['address' => $address]);
        }

        return array_map(fn (string $address): IpAddress => $created[$address], ['192.168.15.1', '192.168.15.2', '192.168.15.10', '192.168.15.20', '192.168.15.100']);
    }

    public function test_the_sort_key_orders_addresses_numerically_with_ipv4_before_ipv6(): void
    {
        $sorted = collect(['2001:db8::10', '10.0.0.10', '2001:db8::2', '10.0.0.9', '9.255.255.255', '::1'])
            ->sortBy(fn (string $address): string => IpNetwork::sortKey($address))->values()->all();

        $this->assertSame(['9.255.255.255', '10.0.0.9', '10.0.0.10', '::1', '2001:db8::2', '2001:db8::10'], $sorted);
    }

    public function test_the_ip_address_table_sorts_numerically_in_both_directions(): void
    {
        $this->enableApi();
        $ordered = $this->addresses();

        Livewire::test(ListIpAddresses::class)
            ->assertCanSeeTableRecords($ordered, inOrder: true)
            ->sortTable('address', 'desc')->assertCanSeeTableRecords(array_reverse($ordered), inOrder: true);
    }

    public function test_the_api_sorts_by_address_numerically(): void
    {
        $this->administrator();
        $this->addresses();

        $this->getJson('/api/v1/ip-addresses?sort=address')->assertOk()
            ->assertJsonPath('data.*.address', ['192.168.15.1', '192.168.15.2', '192.168.15.10', '192.168.15.20', '192.168.15.100'])
            ->assertJsonMissingPath('data.0.address_sort');
        $this->getJson('/api/v1/ip-addresses?sort=-address')->assertOk()->assertJsonPath('data.0.address', '192.168.15.100');
    }

    public function test_the_update_fills_the_sort_key_of_existing_addresses(): void
    {
        $this->addresses();
        DB::table('ip_addresses')->update(['address_sort' => null]);

        (require database_path('migrations/2026_12_03_150739_add_address_sort_to_ip_addresses_table.php'))->up();

        $this->assertSame(0, DB::table('ip_addresses')->whereNull('address_sort')->count());
        $this->assertSame(['192.168.15.1', '192.168.15.2', '192.168.15.10', '192.168.15.20', '192.168.15.100'], IpAddress::query()->orderBy('address_sort')->pluck('address')->all());
    }
}
