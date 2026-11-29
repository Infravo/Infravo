<?php

namespace Tests\Feature;

use App\Filament\Resources\IpAddresses\Pages\CreateIpAddress;
use App\Filament\Resources\IpAddresses\Pages\EditIpAddress;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\IpAddresses\Pages\ViewIpAddress;
use App\Filament\Resources\Subnets\Pages\CreateSubnet;
use App\Filament\Resources\Subnets\SubnetResource;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LaBoiteACode\FilamentActivityTimeline\ActivityTimeline;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class IpManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    #[DataProvider('canonicalSubnets')]
    public function test_subnets_are_stored_canonically_without_materializing_addresses(string $input, string $canonical, int $family): void
    {
        $subnet = Subnet::factory()->create(['cidr' => $input]);
        $this->assertSame($canonical, $subnet->fresh()->cidr);
        $this->assertSame($family, $subnet->fresh()->family);
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    public static function canonicalSubnets(): array
    {
        return [
            ['192.0.2.129/24', '192.0.2.0/24', 4],
            ['2001:0DB8:0000:0000:0000:0000:0000:1234/64', '2001:db8::/64', 6],
            ['203.0.113.1/0', '0.0.0.0/0', 4],
            ['2001:db8::1/0', '::/0', 6],
            ['2001:db8::1/128', '2001:db8::1/128', 6],
        ];
    }

    #[DataProvider('invalidSubnets')]
    public function test_invalid_cidr_is_rejected_before_storage(string $input): void
    {
        try {
            Subnet::factory()->create(['cidr' => $input]);
            $this->fail('Invalid CIDR was saved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cidr', $exception->errors());
            $this->assertDatabaseCount('subnets', 0);
        }
    }

    public static function invalidSubnets(): array
    {
        return [['kein-netz'], ['192.0.2.0/33'], ['2001:db8::/129'], ['192.0.2.0/-1'], ['999.0.0.0/24'], ['fe80::1%eth0/64']];
    }

    #[DataProvider('usableHosts')]
    public function test_ipv4_boundaries_and_ipv6_addresses_are_usable(string $cidr, string $address, string $canonical): void
    {
        $subnet = Subnet::factory()->create(['cidr' => $cidr]);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => $address]);
        $this->assertSame($canonical, $ip->fresh()->address);
        $this->assertDatabaseCount('ip_addresses', 1);
    }

    public static function usableHosts(): array
    {
        return [
            ['192.0.2.0/30', '192.0.2.1', '192.0.2.1'],
            ['192.0.2.0/30', '192.0.2.2', '192.0.2.2'],
            ['192.0.2.0/31', '192.0.2.0', '192.0.2.0'],
            ['192.0.2.0/31', '192.0.2.1', '192.0.2.1'],
            ['192.0.2.1/32', '192.0.2.1', '192.0.2.1'],
            ['2001:db8::/64', '2001:0DB8:0:0:0:0:0:abcd', '2001:db8::abcd'],
            ['2001:db8::/64', '2001:db8::', '2001:db8::'],
            ['2001:db8::1/128', '2001:db8::1', '2001:db8::1'],
            ['2001:db8::/73', '2001:db8:0:0:007f:ffff:ffff:ffff', '2001:db8::7f:ffff:ffff:ffff'],
        ];
    }

    #[DataProvider('unusableHosts')]
    public function test_invalid_and_out_of_range_addresses_are_rejected(string $cidr, string $address, string $message): void
    {
        $subnet = Subnet::factory()->create(['cidr' => $cidr]);
        try {
            IpAddress::factory()->for($subnet)->create(['address' => $address]);
            $this->fail('Invalid IP address was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame($message, $exception->errors()['address'][0]);
            $this->assertDatabaseCount('ip_addresses', 0);
        }
    }

    public static function unusableHosts(): array
    {
        return [
            ['192.0.2.0/24', '192.0.2.0', 'The IPv4 network address cannot be used as a host address in subnets up to /30.'],
            ['192.0.2.0/24', '192.0.2.255', 'The IPv4 broadcast address cannot be used as a host address in subnets up to /30.'],
            ['0.0.0.0/0', '255.255.255.255', 'The IPv4 broadcast address cannot be used as a host address in subnets up to /30.'],
            ['192.0.2.0/24', '198.51.100.1', 'The IP address is outside the selected subnet.'],
            ['192.0.2.1/32', '192.0.2.2', 'The IP address is outside the selected subnet.'],
            ['192.0.2.0/24', '2001:db8::1', 'The IP address and subnet must use the same IP version.'],
            ['2001:db8::/64', '192.0.2.1', 'The IP address and subnet must use the same IP version.'],
            ['2001:db8::/73', '2001:db8:0:0:0080::', 'The IP address is outside the selected subnet.'],
            ['192.0.2.0/24', '192.000.2.1', 'Please enter a valid IPv4 or IPv6 address.'],
            ['2001:db8::/64', 'fe80::1%eth0', 'Please enter a valid IPv4 or IPv6 address.'],
        ];
    }

    public function test_canonical_subnet_duplicates_are_rejected(): void
    {
        Subnet::factory()->create(['cidr' => '2001:db8::/64']);
        $this->expectException(ValidationException::class);
        Subnet::factory()->create(['cidr' => '2001:0DB8:0000:0000::a/64']);
    }

    public function test_same_subnet_ip_duplicates_are_rejected_after_canonicalization(): void
    {
        $subnet = Subnet::factory()->ipv6()->create(['cidr' => '2001:db8::/64']);
        IpAddress::factory()->for($subnet)->create(['address' => '2001:db8::a']);
        $this->expectException(ValidationException::class);
        IpAddress::factory()->for($subnet)->create(['address' => '2001:0DB8:0:0:0:0:0:a']);
    }

    public function test_overlapping_subnets_can_have_independent_address_records(): void
    {
        foreach (['192.0.2.0/24', '192.0.2.0/25'] as $cidr) {
            $subnet = Subnet::factory()->create(['cidr' => $cidr]);
            IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1']);
        }
        $this->assertDatabaseCount('ip_addresses', 2);
    }

    public function test_occupied_subnets_cannot_be_changed_or_deleted_but_metadata_can_change(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1']);
        $subnet->update(['name' => 'Geänderter Name']);
        $this->assertFalse(SubnetResource::canDelete($subnet));
        try {
            $subnet->update(['cidr' => '198.51.100.0/24']);
            $this->fail('Subnet in use was changed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cidr', $exception->errors());
        }
        $subnet->refresh();
        try {
            $subnet->delete();
            $this->fail('Subnet in use was deleted.');
        } catch (ValidationException $exception) {
            $this->assertSame('A subnet with assigned IP addresses cannot be deleted.', $exception->errors()['cidr'][0]);
        }
        $this->assertDatabaseHas('subnets', ['id' => $subnet->id, 'cidr' => '192.0.2.0/24', 'name' => 'Geänderter Name']);
        $ip->delete();
        $subnet->update(['cidr' => '198.51.100.0/24']);
        $subnet->delete();
        $this->assertModelMissing($subnet);
    }

    public function test_foreign_key_also_blocks_deleting_occupied_subnets_without_model_events(): void
    {
        $subnet = Subnet::factory()->create();
        IpAddress::factory()->for($subnet)->create();
        $this->expectException(QueryException::class);
        DB::table('subnets')->where('id', $subnet->id)->delete();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/infravo/subnets')->assertRedirect('/infravo/login');
    }

    public function test_panel_access_alone_does_not_grant_ip_or_subnet_permissions(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user)->get('/infravo/subnets')->assertForbidden();
        $this->get('/infravo/ip-addresses')->assertForbidden();
        $this->get('/infravo/subnets/create')->assertForbidden();
        $this->get('/infravo/ip-addresses/create')->assertForbidden();
    }

    public function test_each_crud_permission_and_import_permission_is_enforced_by_the_gate(): void
    {
        $user = User::factory()->create();
        $subnet = Subnet::factory()->create();
        $ip = IpAddress::factory()->for($subnet)->create();
        foreach ([$subnet, $ip] as $record) {
            foreach (['viewAny', 'view', 'create', 'update', 'delete'] as $ability) {
                $target = in_array($ability, ['viewAny', 'create']) ? $record::class : $record;
                $this->assertTrue(Gate::forUser($user)->denies($ability, $target));
                $permission = ucfirst($ability).':'.class_basename($record);
                $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
                $this->assertTrue(Gate::forUser($user)->allows($ability, $target));
                $user->revokePermissionTo($permission);
            }
        }
        $user->givePermissionTo(Permission::findOrCreate('Import:IpAddress', 'web'));
        $this->assertTrue(Gate::forUser($user)->denies('import', IpAddress::class));
        foreach (['Create:IpAddress', 'Update:IpAddress'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->assertTrue(Gate::forUser($user)->allows('import', IpAddress::class));
    }

    public function test_forms_create_edit_and_delete_valid_addresses_with_german_validation_errors(): void
    {
        $this->loginAdministrator();
        Livewire::test(CreateSubnet::class)->fillForm(['name' => 'Dokumentationsnetz', 'cidr' => '192.0.2.123/24'])
            ->call('create')->assertHasNoFormErrors();
        $subnet = Subnet::sole();
        $asset = Asset::factory()->create();
        Livewire::test(CreateIpAddress::class)->fillForm(['subnet_id' => $subnet->id, 'address' => '192.0.2.255', 'status' => 'available', 'asset_id' => $asset->id])
            ->call('create')->assertHasFormErrors(['address'])
            ->assertSee('The IPv4 broadcast address cannot be used as a host address in subnets up to /30.');
        Livewire::test(CreateIpAddress::class)->fillForm(['subnet_id' => $subnet->id, 'address' => '192.0.2.1', 'status' => 'available', 'asset_id' => $asset->id])
            ->call('create')->assertHasNoFormErrors();
        $ip = IpAddress::sole();
        Livewire::test(EditIpAddress::class, ['record' => $ip->id])->fillForm(['status' => 'assigned', 'note' => 'Dokumentationsbeispiel'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseHas('ip_addresses', ['id' => $ip->id, 'status' => 'assigned', 'note' => 'Dokumentationsbeispiel']);
        $asset->update(['ip_address_id' => null]);
        Livewire::test(EditIpAddress::class, ['record' => $ip->id])->callAction('delete');
        $this->assertModelMissing($ip);
        $this->assertSame(1, Activity::forSubject($ip)->forEvent('deleted')->count());
    }

    public function test_canonical_ipv6_search_and_status_subnet_filters_find_only_matching_records(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->ipv6()->create(['cidr' => '2001:db8::/64']);
        $wanted = IpAddress::factory()->for($subnet)->create(['address' => '2001:db8::a', 'status' => 'reserved']);
        $other = IpAddress::factory()->for($subnet)->create(['address' => '2001:db8::b']);
        Livewire::test(ListIpAddresses::class)->searchTable('2001:0DB8:0:0:0:0:0:a')
            ->assertCanSeeTableRecords([$wanted])->assertCanNotSeeTableRecords([$other]);
        Livewire::test(ListIpAddresses::class)->filterTable('status', 'reserved')->set('activeTab', 'subnet-'.$subnet->id)
            ->assertCanSeeTableRecords([$wanted])->assertCanNotSeeTableRecords([$other]);
    }

    public function test_actual_changes_render_readably_and_unchanged_saves_do_not_create_update_logs(): void
    {
        $admin = $this->loginAdministrator();
        $ip = IpAddress::factory()->create(['status' => 'available']);
        $ip->update(['status' => 'reserved', 'note' => 'server.example.test']);
        $ip->save();
        $this->assertSame(1, Activity::forSubject($ip)->forEvent('updated')->count());
        $entry = ActivityTimeline::sources()->make('spatie')->forRecord($ip)->events(['updated'])->paginate(10)->entries[0];
        $this->assertSame('available', $entry->changes()->oldValue('status'));
        $this->assertSame('reserved', $entry->changes()->newValue('status'));
        $this->assertSame($admin->id, $entry->causer->getKey());
        Livewire::withoutLazyLoading()->test(ViewIpAddress::class, ['record' => $ip->id])
            ->assertSee('Change history')->assertSee('Reserved')
            ->mountAction('recordHistory')->assertMountedActionModalSee(['Available', 'Reserved', $admin->name, 'updated']);
    }

    public function test_timeline_rechecks_record_read_permission_when_loading_data(): void
    {
        $ip = IpAddress::factory()->create();
        $this->actingAs(User::factory()->create());
        $this->expectException(AuthorizationException::class);
        ActivityTimeline::sources()->make('spatie')->forRecord($ip)->paginate(10);
    }

    public function test_permission_seeders_are_idempotent_and_never_seed_network_records(): void
    {
        $this->seed();
        $this->seed();
        $this->assertDatabaseCount('subnets', 0);
        $this->assertDatabaseCount('ip_addresses', 0);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('permissions', ['name' => 'Import:IpAddress']);
    }

    private function loginAdministrator(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);

        return $admin;
    }
}
