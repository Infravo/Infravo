<?php

namespace Tests\Feature;

use App\Filament\Imports\IpAddressImporter;
use App\Filament\Resources\Subnets\Pages\ViewSubnet;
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
use PHPUnit\Framework\Attributes\DataProvider;
use RomanSulzhyk\FilamentImport\Importing\ImportResult;
use RomanSulzhyk\FilamentImport\Importing\ImportRunner;
use RomanSulzhyk\FilamentImport\Importing\TooManyRowsForSyncImport;
use RomanSulzhyk\FilamentImport\Reading\ReaderFactory;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class IpImportTest extends TestCase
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

    #[DataProvider('formats')]
    public function test_csv_tsv_and_xlsx_upsert_canonical_ips_only_in_the_selected_subnet(string $format): void
    {
        $admin = $this->loginAdministrator();
        $subnet = Subnet::factory()->ipv6()->create(['cidr' => '2001:db8::/64']);
        $otherSubnet = Subnet::factory()->ipv6()->create(['cidr' => '2001:db8::/65']);
        $otherIp = IpAddress::factory()->for($otherSubnet)->create(['address' => '2001:db8::a', 'note' => 'Bleibt erhalten']);
        $headers = ['IP-Adresse', 'Status', 'Hostname', 'Notiz', 'subnet_id', 'id'];
        $path = $this->spreadsheet($format, [
            $headers,
            ['2001:0DB8:0:0:0:0:0:a', 'Reserviert', 'server.example.test', 'Erster Import', $otherSubnet->id, $otherIp->id],
        ]);
        $result = $this->runImport($path, $format, $subnet, $admin);
        $this->assertSame(1, $result->created);
        $this->assertSame(0, $result->failed());
        $ip = $subnet->ipAddresses()->sole();
        $this->assertSame('2001:db8::a', $ip->address);
        $this->assertSame('reserved', $ip->status);
        $this->assertNotSame($otherIp->id, $ip->id);
        $updatedPath = $this->spreadsheet($format, [$headers, ['2001:db8::a', 'Zugewiesen', 'server2.example.test', 'Zweiter Import', $otherSubnet->id, $otherIp->id]]);
        $second = $this->runImport($updatedPath, $format, $subnet, $admin);
        $this->assertSame(0, $second->created);
        $this->assertSame(1, $second->updated);
        $this->assertSame(0, $second->failed());
        $this->assertSame('assigned', $ip->fresh()->status);
        $this->assertSame('Bleibt erhalten', $otherIp->fresh()->note);
        $this->assertDatabaseCount('ip_addresses', 2);
        $activity = Activity::forSubject($ip)->forEvent('updated')->sole();
        $this->assertSame('reserved', $activity->attribute_changes['old']['status']);
        $this->assertSame('assigned', $activity->attribute_changes['attributes']['status']);
        $this->assertSame($admin->id, $activity->causer_id);
    }

    public static function formats(): array
    {
        return [['csv'], ['tsv'], ['xlsx']];
    }

    #[DataProvider('formats')]
    public function test_mac_import_normalizes_values_preserves_unmapped_values_and_clears_mapped_blanks(string $format): void
    {
        $admin = $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $headers = ['IP-Adresse', 'Status', 'Hostname', 'Notiz', 'MAC Adresse'];
        $path = $this->spreadsheet($format, [$headers, ['192.0.2.1', '', '', '', '02-ab-cd-00-00-01']]);
        $result = $this->runImport($path, $format, $subnet, $admin, ['mac_address' => 'MAC Adresse']);
        $this->assertSame(1, $result->created);
        $ip = IpAddress::sole();
        $this->assertSame('02:AB:CD:00:00:01', $ip->mac_address);

        $unmappedPath = $this->spreadsheet($format, [$headers, ['192.0.2.1', '', '', '', '02:00:00:00:00:99']]);
        $this->runImport($unmappedPath, $format, $subnet, $admin);
        $this->assertSame('02:AB:CD:00:00:01', $ip->fresh()->mac_address);
        $missingPath = $this->spreadsheet($format, [array_slice($headers, 0, 4), ['192.0.2.1', '', 'updated.example.test', '']]);
        $this->runImport($missingPath, $format, $subnet, $admin);
        $this->assertSame('02:AB:CD:00:00:01', $ip->fresh()->mac_address);

        $blankPath = $this->spreadsheet($format, [$headers, ['192.0.2.1', '', '', '', '']]);
        $cleared = $this->runImport($blankPath, $format, $subnet, $admin, ['mac_address' => 'MAC Adresse']);
        $this->assertSame(1, $cleared->updated);
        $this->assertNull($ip->fresh()->mac_address);
        $activity = Activity::forSubject($ip)->forEvent('updated')->latest('id')->firstOrFail();
        $this->assertSame('02:AB:CD:00:00:01', $activity->attribute_changes['old']['mac_address']);
        $this->assertNull($activity->attribute_changes['attributes']['mac_address']);
    }

    public function test_an_invalid_import_mac_does_not_overwrite_existing_metadata(): void
    {
        $admin = $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1', 'note' => 'original.example.test', 'mac_address' => '02:00:00:00:00:01']);
        $path = $this->spreadsheet('csv', [
            ['IP-Adresse', 'Status', 'Hostname', 'Notiz', 'MAC-Adresse'],
            ['192.0.2.1', 'assigned', 'rejected.example.test', '', 'invalid'],
        ]);
        $result = $this->runImport($path, 'csv', $subnet, $admin, ['mac_address' => 'MAC-Adresse']);
        $this->assertSame(0, $result->created + $result->updated);
        $this->assertCount(1, $result->failures);
        $this->assertDatabaseHas('ip_addresses', ['id' => $ip->id, 'note' => 'original.example.test', 'mac_address' => '02:00:00:00:00:01', 'status' => 'available']);
        $this->assertSame(0, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    #[DataProvider('macHeaders')]
    public function test_native_upload_action_automatically_maps_mac_header_aliases(string $header): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $file = UploadedFile::fake()->createWithContent('ips.csv', "IP-Adresse,{$header}\n192.0.2.1,02-ab-cd-00-00-01\n");
        Livewire::test(ViewSubnet::class, ['record' => $subnet->id])
            ->mountAction('importIpAddresses')->fillForm(['file' => $file])
            ->callMountedAction()->assertHasNoFormErrors()->assertNotified();
        $this->assertDatabaseHas('ip_addresses', ['subnet_id' => $subnet->id, 'address' => '192.0.2.1', 'mac_address' => '02:AB:CD:00:00:01']);
    }

    public static function macHeaders(): array
    {
        return [['MAC Adresse'], ['MAC-Adresse'], ['mac_address']];
    }

    #[DataProvider('formats')]
    public function test_import_validates_allocation_ranges_and_preserves_blank_or_unmapped_types(string $format): void
    {
        $admin = $this->loginAdministrator();
        $subnet = Subnet::factory()->withAllocationRanges([
            ['type' => 'static', 'start' => '.1', 'end' => '.50'], ['type' => 'dhcp', 'start' => '.51', 'end' => '.100'],
        ])->create(['cidr' => '192.0.2.0/24']);
        $headers = ['IP-Adresse', 'Vergabetyp', 'Status', 'Hostname', 'Notiz'];
        $path = $this->spreadsheet($format, [$headers,
            ['192.0.2.1', 'Statisch', '', '', ''], ['192.0.2.51', 'DHCP', '', '', ''],
            ['192.0.2.101', '', '', '', ''], ['192.0.2.3', 'DHCP', '', '', ''], ['192.0.2.4', 'invalid', '', '', ''],
        ]);
        $result = $this->runImport($path, $format, $subnet, $admin, ['allocation_type' => 'Vergabetyp']);
        $this->assertSame(3, $result->created);
        $this->assertSame(2, $result->failed());
        $static = $subnet->ipAddresses()->where('address', '192.0.2.1')->sole();
        $dhcp = $subnet->ipAddresses()->where('address', '192.0.2.51')->sole();
        $this->assertSame('static', $static->allocation_type);
        $this->assertSame('dhcp', $dhcp->allocation_type);
        $this->assertDatabaseHas('ip_addresses', ['subnet_id' => $subnet->id, 'address' => '192.0.2.101', 'allocation_type' => null]);
        $updatePath = $this->spreadsheet($format, [$headers,
            ['192.0.2.1', '', '', 'updated.example.test', ''], ['192.0.2.51', 'Statisch', '', 'rejected.example.test', ''],
        ]);
        $updated = $this->runImport($updatePath, $format, $subnet, $admin, ['allocation_type' => 'Vergabetyp']);
        $this->assertSame(1, $updated->updated);
        $this->assertSame(1, $updated->failed());
        $this->assertSame('static', $static->fresh()->allocation_type);
        $this->assertSame('dhcp', $dhcp->fresh()->allocation_type);
        $unmappedPath = $this->spreadsheet($format, [$headers, ['192.0.2.1', 'DHCP', '', 'unmapped.example.test', '']]);
        $this->runImport($unmappedPath, $format, $subnet, $admin);
        $this->assertSame('static', $static->fresh()->allocation_type);
        $this->assertSame(0, Activity::forSubject($dhcp)->forEvent('updated')->count());
    }

    public function test_bad_import_rows_report_domain_errors_and_do_not_change_existing_records(): void
    {
        $admin = $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1', 'status' => 'assigned']);
        $path = $this->spreadsheet('csv', [
            ['IP-Adresse', 'Status', 'Hostname', 'Notiz'],
            ['192.0.2.0', 'available', '', ''],
            ['192.0.2.255', 'available', '', ''],
            ['198.51.100.1', 'assigned', '', ''],
            ['2001:db8::1', 'available', '', ''],
            ['ungültig', 'available', '', ''],
            ['192.0.2.1', 'falscher-status', 'bad.example.test', ''],
            ['192.0.2.2', 'available', 'valid.example.test', 'Gültige Zeile'],
        ]);
        $result = $this->runImport($path, 'csv', $subnet, $admin);
        $this->assertSame(6, $result->failed());
        $this->assertSame(1, $result->created);
        $this->assertSame('assigned', $ip->fresh()->status);
        $this->assertDatabaseCount('ip_addresses', 2);
        $this->assertSame('The IPv4 network address cannot be used as a host address in subnets up to /30.', $result->failures[0]->messages[0]);
        $this->assertSame('The IP address is outside the selected subnet.', $result->failures[2]->messages[0]);
        $this->assertSame(0, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    public function test_blank_status_preserves_existing_values_and_blank_text_clears_mapped_fields(): void
    {
        $admin = $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1', 'status' => 'assigned', 'note' => 'Alte Notiz']);
        $path = $this->spreadsheet('csv', [['IP-Adresse', 'Status', 'Hostname', 'Notiz'], ['192.0.2.1', '', '', '']]);
        $result = $this->runImport($path, 'csv', $subnet, $admin);
        $this->assertSame(0, $result->failed());
        $this->assertSame('assigned', $ip->fresh()->status);
        $this->assertNull($ip->fresh()->note);
    }

    public function test_oversized_import_is_refused_before_writing_any_row(): void
    {
        $admin = $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $rows = [['IP-Adresse', 'Status', 'Hostname', 'Notiz']];
        for ($index = 0; $index < 2001; $index++) {
            $rows[] = ['192.0.2.1', 'available', '', ''];
        }
        $path = $this->spreadsheet('csv', $rows);
        try {
            $this->runImport($path, 'csv', $subnet, $admin);
            $this->fail('An oversized import was processed.');
        } catch (TooManyRowsForSyncImport) {
            $this->assertDatabaseCount('ip_addresses', 0);
        }
    }

    public function test_read_only_user_cannot_mount_or_invoke_the_import_action(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('View:Subnet', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('ViewAny:Subnet', 'web'));
        $this->actingAs($user);
        $subnet = Subnet::factory()->create();
        Livewire::test(ViewSubnet::class, ['record' => $subnet->id])
            ->assertActionHidden('importIpAddresses')->call('mountAction', 'importIpAddresses')->assertSet('mountedActions', []);
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    public function test_importer_itself_rechecks_import_permissions_without_the_ui(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $path = $this->spreadsheet('csv', [['IP-Adresse', 'Status', 'Hostname', 'Notiz'], ['192.0.2.1', 'available', '', '']]);
        $result = $this->runImport($path, 'csv', $subnet, $user);
        $this->assertSame(1, $result->failed());
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    public function test_authorized_upload_action_runs_the_real_importer_in_its_fixed_subnet_context(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $file = UploadedFile::fake()->createWithContent('ips.csv', "IP-Adresse,Status,Hostname,Notiz,subnet_id\n192.0.2.1,Reserviert,server.example.test,Import-Test,99999\n");
        Livewire::test(ViewSubnet::class, ['record' => $subnet->id])
            ->mountAction('importIpAddresses')->fillForm(['file' => $file])
            ->fillForm(['columnMap' => ['address' => 'IP-Adresse', 'status' => 'Status', 'note' => 'Notiz'], 'subnet_id' => 99999])
            ->callMountedAction()->assertHasNoFormErrors()->assertNotified();
        $this->assertDatabaseHas('ip_addresses', ['subnet_id' => $subnet->id, 'address' => '192.0.2.1', 'status' => 'reserved']);
        $this->assertDatabaseCount('ip_addresses', 1);
    }

    /** @param list<list<mixed>> $rows */
    private function spreadsheet(string $format, array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'infravo-ip-import-');
        $this->files[] = $path;
        if ($format === 'xlsx') {
            $writer = new Writer;
            $writer->openToFile($path);
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
            $writer->close();
        } else {
            $stream = fopen($path, 'wb');
            foreach ($rows as $row) {
                fputcsv($stream, $row, $format === 'tsv' ? "\t" : ',', escape: '');
            }
            fclose($stream);
        }

        return $path;
    }

    private function runImport(string $path, string $format, Subnet $subnet, User $user, array $columnMap = []): ImportResult
    {
        return (new ImportRunner(
            ReaderFactory::make($path, 'ips.'.$format), IpAddressImporter::class,
            ['address' => 'IP-Adresse', 'status' => 'Status', 'note' => 'Notiz', ...$columnMap],
            ['subnet_id' => $subnet->id], syncRowLimit: 2000,
        ))->run(['user_id' => $user->id, 'file_name' => 'ips.'.$format]);
    }

    private function loginAdministrator(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);

        return $admin;
    }
}
