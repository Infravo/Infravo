<?php

namespace Tests\Feature;

use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class IpSubnetTabsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    public function test_subnet_pills_show_names_with_the_cidr_as_tooltip_and_remain_available_for_empty_results(): void
    {
        $this->loginReader(['ViewAny:Subnet', 'View:Subnet']);
        $ipv4 = Subnet::factory()->create(['name' => 'Standort', 'cidr' => '192.0.2.0/24']);
        $ipv6 = Subnet::factory()->ipv6()->create(['name' => 'Standort', 'cidr' => '2001:db8::/64']);
        IpAddress::factory()->for($ipv4)->create(['address' => '192.0.2.1']);

        $page = Livewire::test(ListIpAddresses::class)
            ->assertSet('activeTab', 'all')
            ->assertSeeHtml('role="tablist"')
            ->assertSeeHtmlInOrder(['All subnets', 'title="Standort (192.0.2.0/24)"', 'Standort', 'title="Standort (2001:db8::/64)"', 'Standort', 'Edit as spreadsheet'])
            ->assertDontSeeHtml('<span class="fi-tabs-item-label"> Standort (192.0.2.0/24)')
            ->assertDontSeeHtml('fi-ta-header-filter-cell');
        $this->assertNotNull($page->instance()->getTable()->getFilter('subnet'));
        $page->set('activeTab', 'subnet-'.$ipv6->id)->assertCountTableRecords(0)
            ->assertSee('All subnets')->assertSee('Standort (192.0.2.0/24)')
            ->set('activeTab', 'all')->assertCountTableRecords(1);
    }

    public function test_selection_uses_subnet_identity_and_can_change_and_clear(): void
    {
        $this->loginReader(['ViewAny:Subnet', 'View:Subnet']);
        $wide = Subnet::factory()->create(['name' => 'Standort', 'cidr' => '192.0.2.0/24']);
        $narrow = Subnet::factory()->create(['name' => 'Standort', 'cidr' => '192.0.2.0/25']);
        $ipv6 = Subnet::factory()->ipv6()->create(['cidr' => '2001:db8::/64']);
        $wideIp = IpAddress::factory()->for($wide)->create(['address' => '192.0.2.1']);
        $narrowIp = IpAddress::factory()->for($narrow)->create(['address' => '192.0.2.2']);
        $ipv6Ip = IpAddress::factory()->for($ipv6)->create(['address' => '2001:db8::1']);

        Livewire::test(ListIpAddresses::class)
            ->set('activeTab', 'subnet-'.$wide->id)
            ->assertCanSeeTableRecords([$wideIp])->assertCanNotSeeTableRecords([$narrowIp, $ipv6Ip])
            ->set('activeTab', 'subnet-'.$narrow->id)
            ->assertCanSeeTableRecords([$narrowIp])->assertCanNotSeeTableRecords([$wideIp, $ipv6Ip])
            ->set('activeTab', 'subnet-'.$ipv6->id)
            ->assertCanSeeTableRecords([$ipv6Ip])->assertCanNotSeeTableRecords([$wideIp, $narrowIp])
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$wideIp, $narrowIp, $ipv6Ip]);
    }

    public function test_subnet_tab_labels_escape_user_supplied_names(): void
    {
        $this->loginReader(['ViewAny:Subnet', 'View:Subnet']);
        $name = '<script>alert("subnet")</script>';
        Subnet::factory()->create(['name' => $name, 'cidr' => '192.0.2.0/24']);

        Livewire::test(ListIpAddresses::class)->assertSee($name)->assertSeeHtml('title="'.e($name.' (192.0.2.0/24)').'"')
            ->assertDontSeeHtml($name);
    }

    public function test_tabs_preserve_applied_and_pending_status_search_and_sort_and_reset_pagination(): void
    {
        $this->loginReader(['ViewAny:Subnet', 'View:Subnet']);
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $first = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1', 'status' => 'reserved']);
        $second = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.2', 'status' => 'reserved']);
        $available = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.3']);
        $other = IpAddress::factory()->create(['status' => 'reserved']);
        $unmatched = IpAddress::factory()->create(['status' => 'reserved']);
        foreach ([[$first, 'match-a'], [$second, 'match-b'], [$available, 'match-c'], [$other, 'match-d'], [$unmatched, 'different-host']] as [$ip, $name]) {
            Asset::factory()->create(['name' => $name, 'ip_address_id' => $ip->id]);
        }

        Livewire::test(ListIpAddresses::class)
            ->set('tableRecordsPerPage', 5)
            ->set('tableDeferredFilters.status.value', 'reserved')
            ->assertCanSeeTableRecords([$available, $other])
            ->set('activeTab', 'subnet-'.$subnet->id)
            ->assertCanSeeTableRecords([$first, $second, $available])
            ->assertSet('tableDeferredFilters.status.value', 'reserved')
            ->call('applyTableFilters')
            ->searchTable('match')->sortTable('asset.name', 'desc')
            ->call('gotoPage', 2)
            ->set('activeTab', 'all')
            ->assertSet('paginators.page', 1)
            ->assertSet('tableSearch', 'match')->assertSet('tableFilters.status.value', 'reserved')
            ->assertCanSeeTableRecords([$other, $second, $first], inOrder: true)
            ->assertCanNotSeeTableRecords([$available, $unmatched])
            ->set('activeTab', 'subnet-'.$subnet->id)
            ->assertCanSeeTableRecords([$second, $first], inOrder: true)
            ->assertCanNotSeeTableRecords([$available, $other, $unmatched])
            ->assertCountTableRecords(2);
    }

    #[DataProvider('invalidTabs')]
    public function test_unknown_or_crafted_tab_ids_return_no_addresses(string $tab): void
    {
        $this->loginReader(['ViewAny:Subnet', 'View:Subnet']);
        $ip = IpAddress::factory()->create();

        Livewire::withQueryParams(['tab' => $tab])->test(ListIpAddresses::class)
            ->assertCanNotSeeTableRecords([$ip])->assertCountTableRecords(0);
    }

    public static function invalidTabs(): array
    {
        return [['subnet-999999'], ['subnet-1 OR 1=1'], ['unknown']];
    }

    #[DataProvider('incompleteSubnetPermissions')]
    public function test_incomplete_subnet_read_rights_hide_the_pills_and_refuse_forged_tab_selection(array $permissions): void
    {
        $this->loginReader($permissions);
        $secret = Subnet::factory()->create(['name' => 'Vertrauliches Netz', 'cidr' => '192.0.2.0/24']);
        $ip = IpAddress::factory()->for(Subnet::factory()->state(['name' => 'Bekanntes Netz', 'cidr' => '198.51.100.0/24']))->create();

        $page = Livewire::test(ListIpAddresses::class)
            ->assertDontSee('Vertrauliches Netz')
            ->assertDontSeeHtml('role="tablist"')->assertCanSeeTableRecords([$ip]);
        $this->assertSame([], $page->instance()->getTabs());
        $page->set('activeTab', 'subnet-'.$secret->id)->assertCountTableRecords(0)
            ->assertDontSee('Vertrauliches Netz')
            ->set('activeTab', 'all')->assertCanSeeTableRecords([$ip])
            ->call('getTabs')->assertForbidden();
    }

    public static function incompleteSubnetPermissions(): array
    {
        return [
            'no subnet rights' => [[]],
            'list only' => [['ViewAny:Subnet']],
            'record only' => [['View:Subnet']],
        ];
    }

    #[DataProvider('revokedSubnetPermissions')]
    public function test_revoked_rights_remove_subnet_labels_and_refuse_the_previously_selected_tab(string $permission): void
    {
        $reader = $this->loginReader(['ViewAny:Subnet', 'View:Subnet']);
        $subnet = Subnet::factory()->create(['name' => 'Vertrauliches Netz', 'cidr' => '192.0.2.0/24']);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1']);
        $page = Livewire::test(ListIpAddresses::class)->set('activeTab', 'subnet-'.$subnet->id)
            ->assertCanSeeTableRecords([$ip])->assertSee('Vertrauliches Netz (192.0.2.0/24)');
        $reader->revokePermissionTo($permission);

        $page->call('$refresh')->assertCountTableRecords(0)
            ->assertDontSee('Vertrauliches Netz')->assertDontSeeHtml('role="tablist"');
        $this->assertSame([], $page->instance()->getTabs());
        $page->set('activeTab', 'subnet-'.$subnet->id)->assertCountTableRecords(0)
            ->set('activeTab', 'all')->assertCanSeeTableRecords([$ip]);
    }

    public static function revokedSubnetPermissions(): array
    {
        return [['ViewAny:Subnet'], ['View:Subnet']];
    }

    public function test_several_addresses_can_be_deleted_at_once_except_those_assigned_to_a_device(): void
    {
        $this->loginReader(['ViewAny:Subnet', 'View:Subnet', 'Delete:IpAddress']);
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        [$first, $second, $assigned] = collect(['192.0.2.1', '192.0.2.2', '192.0.2.3'])->map(fn (string $address): IpAddress => IpAddress::factory()->for($subnet)->create(['address' => $address]))->all();
        Asset::factory()->create(['ip_address_id' => $assigned->id]);

        Livewire::test(ListIpAddresses::class)->callTableBulkAction('delete', [$first, $second, $assigned]);

        app(NotificationMailbox::class)->flush();
        $notifications = new Notifications;
        $notifications->mount();
        $notifications->pullNotifications();
        $this->assertSame([['Deleted 2 of 3', '<p>1 address is still assigned to a device and was not deleted.</p>']], $notifications->notifications->map(fn (Notification $notification): array => [$notification->getTitle(), $notification->getBody()])->values()->all());

        $this->assertSame(['192.0.2.3'], IpAddress::query()->pluck('address')->all());
    }

    public function test_deleting_several_addresses_needs_the_delete_permission(): void
    {
        $this->loginReader(['ViewAny:Subnet', 'View:Subnet']);

        Livewire::test(ListIpAddresses::class)->assertTableBulkActionHidden('delete');
    }

    public function test_addresses_can_be_filtered_by_several_subnets_when_subnets_are_readable(): void
    {
        $this->loginReader(['ViewAny:Subnet', 'View:Subnet']);
        $office = IpAddress::factory()->for(Subnet::factory()->create(['cidr' => '192.0.2.0/24']))->create(['address' => '192.0.2.1']);
        $servers = IpAddress::factory()->for(Subnet::factory()->create(['cidr' => '198.51.100.0/24']))->create(['address' => '198.51.100.1']);
        $guests = IpAddress::factory()->for(Subnet::factory()->create(['cidr' => '203.0.113.0/24']))->create(['address' => '203.0.113.1']);

        Livewire::test(ListIpAddresses::class)->filterTable('subnet', [$office->subnet_id, $servers->subnet_id])
            ->assertCanSeeTableRecords([$office, $servers])->assertCanNotSeeTableRecords([$guests]);

        $this->loginReader([]);
        Livewire::test(ListIpAddresses::class)->assertTableFilterHidden('subnet');
    }

    private function loginReader(array $subnetPermissions): User
    {
        $reader = User::factory()->create();
        $reader->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:IpAddress', 'View:IpAddress', ...$subnetPermissions] as $permission) {
            $reader->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($reader);

        return $reader;
    }
}
