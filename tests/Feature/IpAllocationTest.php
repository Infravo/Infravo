<?php

namespace Tests\Feature;

use App\Filament\Resources\IpAddresses\Pages\CreateIpAddress;
use App\Filament\Resources\IpAddresses\Pages\EditIpAddress;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\IpAddresses\Pages\ViewIpAddress;
use App\Filament\Resources\Subnets\Pages\CreateSubnet;
use App\Filament\Resources\Subnets\Pages\EditSubnet;
use App\Filament\Resources\Subnets\Pages\ViewSubnet;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class IpAllocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    public function test_multiple_ranges_are_normalized_sorted_and_rendered_in_the_german_timeline(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $subnet->update(['allocation_ranges' => [
            ['type' => 'dhcp', 'start' => '.51', 'end' => '.100'],
            ['type' => 'static', 'start' => '192.0.2.1', 'end' => '.50'],
            ['type' => 'static', 'start' => '.150', 'end' => '.200'],
        ]]);
        $this->assertSame([
            ['static', '192.0.2.1', '192.0.2.50'],
            ['dhcp', '192.0.2.51', '192.0.2.100'],
            ['static', '192.0.2.150', '192.0.2.200'],
        ], array_map(fn (array $range): array => [$range['type'], $range['start'], $range['end']], $subnet->fresh()->allocation_ranges));
        $subnet->refresh()->save();
        $activity = Activity::forSubject($subnet)->forEvent('updated')->sole();
        $this->assertNull($activity->attribute_changes['old']['allocation_ranges']);
        $this->assertCount(3, $activity->attribute_changes['attributes']['allocation_ranges']);
        Livewire::test(ViewSubnet::class, ['record' => $subnet->id])->assertSee('IP allocation ranges')
            ->assertSee('Static')->assertSee('DHCP')->assertSee('192.0.2.150')->assertSee('192.0.2.200');
    }

    #[DataProvider('invalidRanges')]
    public function test_invalid_ranges_do_not_replace_subnet_configuration(string $cidr, mixed $ranges, string $message): void
    {
        $subnet = Subnet::factory()->create(['cidr' => $cidr]);
        try {
            $subnet->update(['allocation_ranges' => $ranges]);
            $this->fail('Invalid range was saved.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, $exception->errors()['allocation_ranges'][0]);
        }
        $this->assertNull($subnet->fresh()->allocation_ranges);
        $this->assertSame(0, Activity::forSubject($subnet)->forEvent('updated')->count());
    }

    public static function invalidRanges(): array
    {
        return [
            'invalid structure' => ['192.0.2.0/24', 'invalid', 'valid IP allocation ranges'],
            'missing type' => ['192.0.2.0/24', [['start' => '.1', 'end' => '.2']], 'static or DHCP'],
            'invalid type' => ['192.0.2.0/24', [['type' => 'unknown', 'start' => '.1', 'end' => '.2']], 'static or DHCP'],
            'missing start' => ['192.0.2.0/24', [['type' => 'static', 'end' => '.2']], 'start and end address'],
            'missing end' => ['192.0.2.0/24', [['type' => 'static', 'start' => '.1']], 'start and end address'],
            'reversed' => ['192.0.2.0/24', [['type' => 'static', 'start' => '.20', 'end' => '.2']], 'start address must not be after'],
            'network address' => ['192.0.2.0/24', [['type' => 'static', 'start' => '.0', 'end' => '.2']], 'IPv4 network address'],
            'broadcast' => ['192.0.2.0/24', [['type' => 'static', 'start' => '.1', 'end' => '.255']], 'IPv4 broadcast address'],
            'outside' => ['192.0.2.0/25', [['type' => 'static', 'start' => '.1', 'end' => '.200']], 'outside the selected subnet'],
            'wrong IP version' => ['192.0.2.0/24', [['type' => 'static', 'start' => '2001:db8::1', 'end' => '2001:db8::2']], 'same IP version'],
            'invalid address' => ['192.0.2.0/24', [['type' => 'static', 'start' => '<script>alert(1)</script>', 'end' => '.2']], 'valid IPv4 or IPv6 address'],
            'ambiguous short form' => ['192.0.2.0/23', [['type' => 'static', 'start' => '.1', 'end' => '.2']], 'only unambiguous in IPv4 subnets from /24 to /32'],
            'IPv6 short form' => ['2001:db8::/64', [['type' => 'static', 'start' => '.1', 'end' => '.2']], 'only unambiguous in IPv4 subnets from /24 to /32'],
            'overlapping types' => ['192.0.2.0/24', [['type' => 'static', 'start' => '.1', 'end' => '.50'], ['type' => 'dhcp', 'start' => '.50', 'end' => '.60']], 'must not overlap'],
            'overlapping same type' => ['192.0.2.0/24', [['type' => 'static', 'start' => '.1', 'end' => '.50'], ['type' => 'static', 'start' => '.10', 'end' => '.20']], 'must not overlap'],
        ];
    }

    #[DataProvider('usableRanges')]
    public function test_usable_boundaries_and_huge_networks_produce_the_next_free_address(string $cidr, string $start, string $end, string $first, ?string $next): void
    {
        $subnet = Subnet::factory()->withAllocationRanges([['type' => 'static', 'start' => $start, 'end' => $end]])->create(['cidr' => $cidr]);
        $this->assertSame($first, $subnet->nextAvailableAddress('static'));
        IpAddress::factory()->for($subnet)->create(['address' => $first, 'status' => 'available']);
        $this->assertSame($next, $subnet->nextAvailableAddress('static'));
        $this->assertNull($subnet->nextAvailableAddress('dhcp'));
    }

    public static function usableRanges(): array
    {
        return [
            'IPv4 /31' => ['192.0.2.0/31', '.0', '.1', '192.0.2.0', '192.0.2.1'],
            'IPv4 /32' => ['192.0.2.17/32', '.17', '.17', '192.0.2.17', null],
            'IPv4 /0' => ['0.0.0.0/0', '0.0.0.1', '255.255.255.254', '0.0.0.1', '0.0.0.2'],
            'IPv6 /0' => ['::/0', '::', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', '::', '::1'],
            'IPv6 /128' => ['2001:db8::1/128', '2001:0DB8:0:0::1', '2001:db8::1', '2001:db8::1', null],
            'IPv6 last address' => ['ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff/128', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', null],
        ];
    }

    public function test_all_recorded_ips_block_suggestions_and_disjoint_ranges_are_used_in_numeric_order(): void
    {
        $subnet = $this->configuredSubnet();
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.3', 'allocation_type' => 'static', 'status' => 'assigned']);
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1', 'status' => 'available']);
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.2', 'allocation_type' => 'static', 'status' => 'reserved']);
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.10']);
        $other = Subnet::factory()->create(['cidr' => '192.0.2.0/25']);
        IpAddress::factory()->for($other)->create(['address' => '192.0.2.11']);
        $this->assertSame('192.0.2.11', $subnet->nextAvailableAddress('static'));
        $this->assertSame('192.0.2.51', $subnet->nextAvailableAddress('dhcp'));
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.11']);
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.12']);
        $this->assertNull($subnet->nextAvailableAddress('static'));
        $this->assertSame('192.0.2.51', $subnet->nextAvailableAddress('dhcp'));
    }

    #[DataProvider('carryRanges')]
    public function test_suggestions_handle_binary_carries_across_octets_and_ipv6_groups(string $cidr, string $start, string $end, array $occupied, string $expected): void
    {
        $subnet = Subnet::factory()->withAllocationRanges([['type' => 'static', 'start' => $start, 'end' => $end]])->create(['cidr' => $cidr]);
        foreach ($occupied as $address) {
            IpAddress::factory()->for($subnet)->create(['address' => $address]);
        }
        $this->assertSame($expected, $subnet->nextAvailableAddress('static'));
    }

    public static function carryRanges(): array
    {
        return [
            'IPv4 octet' => ['192.0.2.0/23', '192.0.2.254', '192.0.3.2', ['192.0.2.255', '192.0.2.254'], '192.0.3.0'],
            'IPv6 group' => ['2001:db8::/64', '2001:db8::fffe', '2001:db8::1:2', ['2001:db8::ffff', '2001:db8::fffe'], '2001:db8::1:0'],
        ];
    }

    public function test_manual_type_must_match_a_configured_range_and_untyped_legacy_records_remain_usable(): void
    {
        $subnet = $this->configuredSubnet();
        try {
            IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.51', 'allocation_type' => 'static']);
            $this->fail('Wrong allocation type was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame('The IP address is not in any Static allocation range of the selected subnet.', $exception->errors()['address'][0]);
        }
        $legacy = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.22']);
        $legacy->update(['note' => 'legacy.example.test']);
        $this->assertNull($legacy->fresh()->allocation_type);
        $this->assertSame('192.0.2.22', $legacy->address);
        $this->assertArrayNotHasKey('allocation_type', Activity::forSubject($legacy)->forEvent('updated')->sole()->attribute_changes['attributes']);
        $unconfigured = Subnet::factory()->create();
        $manual = IpAddress::factory()->for($unconfigured)->create(['allocation_type' => 'dhcp']);
        $this->assertSame('dhcp', $manual->fresh()->allocation_type);
    }

    public function test_range_changes_cannot_strand_typed_ips_but_can_be_expanded_or_removed(): void
    {
        $subnet = $this->configuredSubnet();
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.2', 'allocation_type' => 'static']);
        $original = $subnet->fresh()->allocation_ranges;
        try {
            $subnet->update(['allocation_ranges' => [['type' => 'dhcp', 'start' => '.1', 'end' => '.100']]]);
            $this->fail('Contradictory range change was saved.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('192.0.2.2 (Static)', $exception->errors()['allocation_ranges'][0]);
        }
        $this->assertSame($original, $subnet->fresh()->allocation_ranges);
        $subnet->refresh()->update(['allocation_ranges' => [['type' => 'static', 'start' => '.1', 'end' => '.50']]]);
        $subnet->update(['allocation_ranges' => []]);
        $this->assertNull($subnet->fresh()->allocation_ranges);
        $this->assertSame('static', $ip->fresh()->allocation_type);
        $this->assertSame(2, Activity::forSubject($subnet)->forEvent('updated')->count());
    }

    public function test_a_suggestion_is_not_a_reservation_and_duplicate_saves_are_still_rejected(): void
    {
        $subnet = $this->configuredSubnet();
        $first = $subnet->nextAvailableAddress('static');
        $second = $subnet->nextAvailableAddress('static');
        $this->assertSame('192.0.2.1', $first);
        $this->assertSame($first, $second);
        $this->assertDatabaseCount('ip_addresses', 0);
        IpAddress::factory()->for($subnet)->create(['address' => $first, 'allocation_type' => 'static']);
        try {
            IpAddress::factory()->for($subnet)->create(['address' => $second, 'allocation_type' => 'static']);
            $this->fail('Duplicate suggestion was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame('This IP address already exists in this subnet.', $exception->errors()['address'][0]);
        }
        $this->assertDatabaseCount('ip_addresses', 1);
    }

    public function test_create_preloads_subnets_and_refreshes_suggestions_when_subnet_or_type_changes(): void
    {
        $this->loginAdministrator();
        $subnet = $this->configuredSubnet();
        $other = Subnet::factory()->withAllocationRanges([['type' => 'dhcp', 'start' => '.200', 'end' => '.210']])->create(['cidr' => '198.51.100.0/24']);
        $manual = Subnet::factory()->create();
        $page = Livewire::test(CreateIpAddress::class)->assertFormFieldExists('subnet_id', function (Select $field) use ($subnet, $other, $manual): bool {
            $this->assertTrue($field->isPreloaded());
            $this->assertCount(3, $field->getOptions());
            $this->assertArrayHasKey($subnet->id, $field->getOptions());
            $this->assertArrayHasKey($other->id, $field->getOptions());
            $this->assertArrayHasKey($manual->id, $field->getOptions());

            return true;
        })->assertSet('data.allocation_type', 'static');
        $page->set('data.subnet_id', $subnet->id)->assertSet('data.address', '192.0.2.1')
            ->set('data.address', '192.0.2.3')->set('data.note', 'manual.example.test')->assertSet('data.address', '192.0.2.3')
            ->set('data.allocation_type', 'dhcp')->assertSet('data.address', '192.0.2.51')
            ->set('data.subnet_id', $other->id)->assertSet('data.address', '198.51.100.200')
            ->set('data.allocation_type', 'static')->assertSet('data.address', null)->assertSee('No allocation range is configured for')
            ->set('data.subnet_id', $manual->id)->assertSet('data.address', null)->assertSee('in the subnet manually');
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    public function test_create_clears_the_address_and_explains_an_exhausted_pool(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->withAllocationRanges([['type' => 'static', 'start' => '.1', 'end' => '.1']])->create(['cidr' => '192.0.2.0/24']);
        IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1']);
        Livewire::test(CreateIpAddress::class)->set('data.address', '192.0.2.99')->set('data.subnet_id', $subnet->id)
            ->assertSet('data.address', null)->assertSee('are already recorded')->call('create')->assertHasFormErrors(['address']);
        $this->assertDatabaseCount('ip_addresses', 1);
    }

    public function test_create_saves_manual_addresses_in_the_matching_pool_and_rejects_a_wrong_type(): void
    {
        $this->loginAdministrator();
        $subnet = $this->configuredSubnet();
        $page = Livewire::test(CreateIpAddress::class)->set('data.subnet_id', $subnet->id)
            ->set('data.asset_id', Asset::factory()->create()->id)->set('data.address', '192.0.2.51')->call('create')->assertHasFormErrors(['address']);
        $this->assertDatabaseCount('ip_addresses', 0);
        $page->set('data.address', '192.0.2.3')->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('ip_addresses', ['subnet_id' => $subnet->id, 'address' => '192.0.2.3', 'allocation_type' => 'static', 'status' => 'available']);
    }

    public function test_edit_preserves_legacy_type_and_never_replaces_the_address_reactively(): void
    {
        $this->loginAdministrator();
        $subnet = $this->configuredSubnet();
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.2']);
        Asset::factory()->create(['ip_address_id' => $ip->id]);
        $other = Subnet::factory()->create(['cidr' => '198.51.100.0/24']);
        $page = Livewire::test(EditIpAddress::class, ['record' => $ip->id])->assertFormSet(['allocation_type' => null, 'address' => '192.0.2.2'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNull($ip->fresh()->allocation_type);
        $this->assertSame(0, Activity::forSubject($ip)->forEvent('updated')->count());
        $page->set('data.allocation_type', 'dhcp')->assertSet('data.address', '192.0.2.2')->call('save')->assertHasFormErrors(['address']);
        $this->assertNull($ip->fresh()->allocation_type);
        $page->set('data.allocation_type', 'static')->call('save')->assertHasNoFormErrors();
        $this->assertSame('static', $ip->fresh()->allocation_type);
        Livewire::test(ViewIpAddress::class, ['record' => $ip->id])->assertSee('Allocation type')->assertSee('Static');
        $page->set('data.subnet_id', $other->id)->assertSet('data.address', '192.0.2.2')->call('save')->assertHasFormErrors(['address']);
        $this->assertSame($subnet->id, $ip->fresh()->subnet_id);
    }

    public function test_subnet_forms_save_ranges_and_report_overlaps_without_writing(): void
    {
        $this->loginAdministrator();
        Livewire::test(CreateSubnet::class)->fillForm(['name' => 'Poolnetz', 'cidr' => '192.0.2.0/24', 'allocation_ranges' => [
            ['type' => 'static', 'start' => '.1', 'end' => '.50'], ['type' => 'dhcp', 'start' => '.51', 'end' => '.100'],
        ]])->call('create')->assertHasNoFormErrors();
        $subnet = Subnet::sole();
        $this->assertSame('192.0.2.50', $subnet->allocation_ranges[0]['end']);
        Livewire::test(EditSubnet::class, ['record' => $subnet->id])->fillForm(['allocation_ranges' => [
            ['type' => 'static', 'start' => '.1', 'end' => '.50'], ['type' => 'dhcp', 'start' => '.50', 'end' => '.100'],
        ]])->call('save')->assertHasFormErrors(['allocation_ranges'])->assertSee('must not overlap');
        $this->assertSame('192.0.2.51', $subnet->fresh()->allocation_ranges[1]['start']);
        $this->assertSame(0, Activity::forSubject($subnet)->forEvent('updated')->count());
    }

    #[DataProvider('missingSubnetPermissions')]
    public function test_unauthorized_subnets_are_not_preloaded_or_usable_for_forged_creates(?string $permission): void
    {
        $subnet = $this->configuredSubnet();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (array_filter(['ViewAny:IpAddress', 'View:IpAddress', 'Create:IpAddress', $permission]) as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);
        Livewire::test(CreateIpAddress::class)->assertFormFieldExists('subnet_id', function (Select $field): bool {
            $this->assertSame([], $field->getOptions());

            return true;
        })->set('data.subnet_id', $subnet->id)->assertSet('data.address', null)
            ->set('data.address', '192.0.2.1')->call('create')->assertHasFormErrors(['subnet_id']);
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    public static function missingSubnetPermissions(): array
    {
        return ['keine Subnetzrechte' => [null], 'nur Listenrecht' => ['ViewAny:Subnet'], 'nur Leserecht' => ['View:Subnet']];
    }

    public function test_reloaded_subnet_metadata_saves_do_not_log_unchanged_json_ranges(): void
    {
        $subnet = $this->configuredSubnet();
        $subnet->refresh()->update(['description' => 'Neue Beschreibung']);
        $activity = Activity::forSubject($subnet)->forEvent('updated')->sole();
        $this->assertSame(['description' => 'Neue Beschreibung'], $activity->attribute_changes['attributes']);
        $this->assertArrayNotHasKey('allocation_ranges', $activity->attribute_changes['old']);
        $this->assertCount(3, $subnet->fresh()->allocation_ranges);
    }

    public function test_invalid_allocation_type_is_rejected_even_without_configured_ranges(): void
    {
        try {
            IpAddress::factory()->create(['allocation_type' => 'unknown']);
            $this->fail('Invalid allocation type was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame('Please select Static, DHCP or DHCP Fixed as the allocation type.', $exception->errors()['allocation_type'][0]);
        }
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    public function test_ip_editor_without_subnet_read_access_can_keep_the_existing_assignment_and_unknown_type(): void
    {
        $subnet = $this->configuredSubnet();
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.22']);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:IpAddress', 'View:IpAddress', 'Update:IpAddress'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
        Livewire::test(EditIpAddress::class, ['record' => $ip->id])->fillForm(['note' => 'updated.example.test', 'subnet_id' => 999999])
            ->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseHas('ip_addresses', ['id' => $ip->id, 'subnet_id' => $subnet->id, 'address' => '192.0.2.22', 'allocation_type' => null, 'note' => 'updated.example.test']);
    }

    public function test_allocation_type_is_displayed_and_can_be_filtered_independently_of_status(): void
    {
        $this->loginAdministrator();
        $subnet = $this->configuredSubnet();
        $static = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1', 'allocation_type' => 'static']);
        $dhcp = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.51', 'allocation_type' => 'dhcp']);
        $legacy = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.22']);
        Livewire::test(ListIpAddresses::class)->assertSee('Not set')->assertSee('Static')->assertSee('DHCP')
            ->filterTable('allocation_type', 'dhcp')->assertCanSeeTableRecords([$dhcp])->assertCanNotSeeTableRecords([$static, $legacy]);
    }

    private function configuredSubnet(): Subnet
    {
        return Subnet::factory()->withAllocationRanges([
            ['type' => 'static', 'start' => '.10', 'end' => '.12'],
            ['type' => 'static', 'start' => '.1', 'end' => '.3'],
            ['type' => 'dhcp', 'start' => '.51', 'end' => '.52'],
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
