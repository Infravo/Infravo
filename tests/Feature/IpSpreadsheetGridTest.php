<?php

namespace Tests\Feature;

use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class IpSpreadsheetGridTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    public function test_normal_list_keeps_detail_navigation_and_refuses_writes_until_the_mode_is_enabled(): void
    {
        $this->loginEditor();
        $ip = IpAddress::factory()->create();
        $key = (string) $ip->id;
        $page = Livewire::test(ListIpAddresses::class)->assertSee('Edit as spreadsheet');
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $gridControllers = $xpath->query('//*[contains(@x-data, "spreadsheetGrid(")]');
        $this->assertSame(1, $gridControllers->length);
        $this->assertSame(1, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-ta-header-toolbar ")]//*[contains(@x-data, "spreadsheetGrid(")]')->length);
        $this->assertTrue($gridControllers->item(0)->hasAttribute('wire:ignore'));
        $this->assertSame(url('/infravo/ip-addresses/'.$ip->id), $page->instance()->getTable()->getRecordUrl($ip));

        $page->call('saveSpreadsheetGrid', [$key => ['status' => 'reserved']])->assertReturned([
            'saved' => [], 'errors' => [$key => ['*' => ['Spreadsheet mode is off.']]], 'values' => [],
        ]);

        $this->assertDatabaseHas('ip_addresses', ['id' => $ip->id, 'status' => 'available']);
        $this->assertSame(0, Activity::forSubject($ip)->forEvent('updated')->count());
        $page->call('toggleSpreadsheetGrid', true)->assertSeeHtml('data-sg-cell');
        $this->assertNull($page->instance()->getTable()->getRecordUrl($ip));
        $page->call('toggleSpreadsheetGrid', false);
        $this->assertSame(url('/infravo/ip-addresses/'.$ip->id), $page->instance()->getTable()->getRecordUrl($ip));
    }

    public function test_editor_can_save_metadata_for_ipv4_and_ipv6_and_each_change_is_audited(): void
    {
        $editor = $this->loginEditor();
        $ipv4 = IpAddress::factory()->create(['status' => 'available']);
        $ipv6 = IpAddress::factory()->for(Subnet::factory()->ipv6())->create(['status' => 'available']);
        $original = [$ipv4->id => $ipv4->address, $ipv6->id => $ipv6->address];
        $changes = [
            (string) $ipv4->id => ['status' => 'reserved', 'note' => 'router.example.test'],
            (string) $ipv6->id => ['status' => 'assigned', 'note' => "IPv6-Server\nZweite Zeile"],
        ];

        Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true)
            ->call('saveSpreadsheetGrid', $changes)->assertReturned([
                'saved' => [(string) $ipv4->id, (string) $ipv6->id], 'errors' => [], 'values' => $changes,
            ]);

        $this->assertDatabaseHas('ip_addresses', ['id' => $ipv4->id, 'status' => 'reserved', 'note' => 'router.example.test', 'address' => $original[$ipv4->id]]);
        $this->assertDatabaseHas('ip_addresses', ['id' => $ipv6->id, 'status' => 'assigned', 'note' => "IPv6-Server\nZweite Zeile", 'address' => $original[$ipv6->id]]);
        foreach ([$ipv4, $ipv6] as $ip) {
            $activity = Activity::forSubject($ip)->forEvent('updated')->sole();
            $this->assertSame($editor->id, $activity->causer_id);
            $this->assertSame('available', $activity->attribute_changes['old']['status']);
            $this->assertSame($changes[$ip->id]['status'], $activity->attribute_changes['attributes']['status']);
        }
    }

    public function test_reader_sees_readonly_cells_and_a_forged_save_is_refused(): void
    {
        $this->loginEditor(write: false);
        $ip = IpAddress::factory()->create();
        $key = (string) $ip->id;

        Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true)->assertSeeHtml('data-sg-readonly')
            ->call('saveSpreadsheetGrid', [$key => ['note' => 'forbidden.example.test', 'mac_address' => '02:00:00:00:00:01', 'allocation_type' => 'static']])->assertReturned([
                'saved' => [], 'errors' => [$key => ['*' => ['You are not allowed to edit this record.']]], 'values' => [],
            ]);

        $this->assertDatabaseHas('ip_addresses', ['id' => $ip->id, 'note' => null, 'mac_address' => null, 'allocation_type' => null]);
        $this->assertSame(0, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    public function test_revoked_update_permission_is_rechecked_when_saving(): void
    {
        $editor = $this->loginEditor();
        $ip = IpAddress::factory()->create();
        $key = (string) $ip->id;
        $page = Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true);
        $editor->revokePermissionTo('Update:IpAddress');

        $page->call('saveSpreadsheetGrid', [$key => ['status' => 'reserved']])->assertReturned([
            'saved' => [], 'errors' => [$key => ['*' => ['You are not allowed to edit this record.']]], 'values' => [],
        ]);

        $this->assertDatabaseHas('ip_addresses', ['id' => $ip->id, 'status' => 'available']);
        $this->assertSame(0, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    #[DataProvider('protectedFields')]
    public function test_unexposed_fields_cannot_be_written_and_other_changes_in_the_row_are_refused(string $field, mixed $value): void
    {
        $this->loginEditor();
        $ip = IpAddress::factory()->create();
        $key = (string) $ip->id;
        $before = $ip->fresh()->getAttributes();

        Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true)
            ->call('saveSpreadsheetGrid', [$key => [$field => $value, 'note' => 'rejected.example.test']])->assertReturned([
                'saved' => [], 'errors' => [$key => [$field => ['This cell is not editable.']]], 'values' => [],
            ]);

        $this->assertSame($before, $ip->fresh()->getAttributes());
        $this->assertSame(0, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    public static function protectedFields(): array
    {
        return [
            'IP address' => ['address', '203.0.113.1'],
            'Subnet' => ['subnet_id', 999999],
            'Record ID' => ['id', 999999],
        ];
    }

    #[DataProvider('invalidMetadata')]
    public function test_invalid_metadata_aborts_the_whole_batch_with_a_cell_error(string $field, mixed $value, string $message): void
    {
        $this->loginEditor();
        $first = IpAddress::factory()->create();
        $invalid = IpAddress::factory()->create();

        Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true)
            ->call('saveSpreadsheetGrid', [
                (string) $first->id => ['note' => 'must-not-save.example.test'],
                (string) $invalid->id => [$field => $value],
            ])->assertReturned([
                'saved' => [],
                'errors' => [
                    (string) $invalid->id => [$field => [$message]],
                    (string) $first->id => ['*' => ['Nothing was saved because other rows have errors.']],
                ],
                'values' => [],
            ]);

        $this->assertDatabaseHas('ip_addresses', ['id' => $first->id, 'note' => null]);
        $this->assertDatabaseHas('ip_addresses', ['id' => $invalid->id, 'note' => null, 'note' => null, 'status' => 'available']);
        $this->assertSame(0, Activity::query()->where('subject_type', IpAddress::class)->where('event', 'updated')->count());
    }

    public static function invalidMetadata(): array
    {
        return [
            'invalid status' => ['status', 'unknown', 'Status is not one of the available options.'],
            'missing status' => ['status', '', 'The Status field is required.'],
            'note too long' => ['note', str_repeat('x', 10001), 'The Note field must not be greater than 10000 characters.'],
            'invalid MAC address' => ['mac_address', 'invalid', 'The MAC address field must be a valid MAC address.'],
            'invalid allocation type' => ['allocation_type', 'unknown', 'Allocation type is not one of the available options.'],
        ];
    }

    public function test_grid_returns_the_canonical_mac_and_can_clear_it_with_an_audited_change(): void
    {
        $this->loginEditor();
        $ip = IpAddress::factory()->create();
        $key = (string) $ip->id;
        $page = Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true);
        $page->call('saveSpreadsheetGrid', [$key => ['mac_address' => '02-ab-cd-00-00-01']])->assertReturned([
            'saved' => [$key], 'errors' => [], 'values' => [$key => ['mac_address' => '02:AB:CD:00:00:01']],
        ]);
        $this->assertSame('02:AB:CD:00:00:01', $ip->fresh()->mac_address);
        $page->call('saveSpreadsheetGrid', [$key => ['mac_address' => '']], [$key => ['mac_address' => '02:AB:CD:00:00:01']])->assertReturned([
            'saved' => [$key], 'errors' => [], 'values' => [$key => ['mac_address' => '']],
        ]);
        $this->assertNull($ip->fresh()->mac_address);
        $this->assertSame(2, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    public function test_grid_classifies_an_ip_and_rejects_a_mismatched_type_atomically(): void
    {
        $this->loginEditor();
        $subnet = Subnet::factory()->withAllocationRanges([
            ['type' => 'static', 'start' => '.1', 'end' => '.50'], ['type' => 'dhcp', 'start' => '.51', 'end' => '.100'],
        ])->create(['cidr' => '192.0.2.0/24']);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1']);
        $other = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.2']);
        $key = (string) $ip->id;
        $otherKey = (string) $other->id;
        $page = Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true);
        $page->call('saveSpreadsheetGrid', [$key => ['allocation_type' => 'static']])->assertReturned([
            'saved' => [$key], 'errors' => [], 'values' => [$key => ['allocation_type' => 'static']],
        ]);
        $this->assertSame('static', $ip->fresh()->allocation_type);
        $activity = Activity::forSubject($ip)->forEvent('updated')->sole();
        $this->assertNull($activity->attribute_changes['old']['allocation_type']);
        $this->assertSame('static', $activity->attribute_changes['attributes']['allocation_type']);
        $page->call('saveSpreadsheetGrid', [$otherKey => ['note' => 'must-not-save.example.test'], $key => ['allocation_type' => 'dhcp']])->assertReturned([
            'saved' => [], 'errors' => [
                $key => ['*' => ['The IP address is not in any DHCP allocation range of the selected subnet.']],
                $otherKey => ['*' => ['Nothing was saved because other rows have errors.']],
            ], 'values' => [],
        ]);
        $this->assertSame('static', $ip->fresh()->allocation_type);
        $this->assertNull($other->fresh()->note);
        $page->call('saveSpreadsheetGrid', [$key => ['note' => 'static.example.test']])->assertReturned([
            'saved' => [$key], 'errors' => [], 'values' => [$key => ['note' => 'static.example.test']],
        ]);
        $this->assertSame('static', $ip->fresh()->allocation_type);
        $this->assertSame(2, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    public function test_model_validation_rolls_back_prior_rows_and_their_audit_logs(): void
    {
        $this->loginEditor();
        $first = IpAddress::factory()->create();
        $invalid = IpAddress::factory()->for(Subnet::factory()->state(['cidr' => '192.0.2.0/24']))->create(['address' => '192.0.2.1']);
        DB::table('ip_addresses')->where('id', $invalid->id)->update(['address' => '198.51.100.1']);

        Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true)
            ->call('saveSpreadsheetGrid', [
                (string) $first->id => ['note' => 'must-rollback.example.test'],
                (string) $invalid->id => ['note' => 'invalid.example.test'],
            ])->assertReturned([
                'saved' => [],
                'errors' => [
                    (string) $invalid->id => ['*' => ['The IP address is outside the selected subnet.']],
                    (string) $first->id => ['*' => ['Nothing was saved because other rows have errors.']],
                ],
                'values' => [],
            ]);

        $this->assertDatabaseHas('ip_addresses', ['id' => $first->id, 'note' => null]);
        $this->assertDatabaseHas('ip_addresses', ['id' => $invalid->id, 'note' => null]);
        $this->assertSame(0, Activity::query()->where('subject_type', IpAddress::class)->where('event', 'updated')->count());
    }

    public function test_changed_cells_are_not_overwritten_when_the_loaded_value_is_stale(): void
    {
        $this->loginEditor();
        $ip = IpAddress::factory()->create(['status' => 'available']);
        $page = Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true);
        $ip->update(['status' => 'assigned']);
        $key = (string) $ip->id;

        $page->call('saveSpreadsheetGrid', [$key => ['status' => 'reserved']], [$key => ['status' => 'available']])->assertReturned([
            'saved' => [], 'errors' => [$key => ['status' => ['Changed by someone else since you loaded the page (now: Assigned). Reload to see it.']]], 'values' => [],
        ]);

        $this->assertDatabaseHas('ip_addresses', ['id' => $ip->id, 'status' => 'assigned']);
        $this->assertSame(1, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    public function test_grid_escapes_note_and_device_name_in_rendered_cells(): void
    {
        $this->loginEditor();
        $unsafe = '<script>alert("test")</script>';
        $ip = IpAddress::factory()->create(['note' => $unsafe]);
        Asset::factory()->create(['name' => $unsafe, 'ip_address_id' => $ip->id]);

        Livewire::test(ListIpAddresses::class)->call('toggleSpreadsheetGrid', true)
            ->toggleAllTableColumns()->assertSeeHtml('&lt;script&gt;')->assertDontSeeHtml($unsafe);
    }

    private function loginEditor(bool $write = true): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:IpAddress', 'View:IpAddress', ...($write ? ['Update:IpAddress'] : [])] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);

        return $user;
    }
}
