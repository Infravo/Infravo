<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Models\Asset;
use App\Models\Role;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use RomanSulzhyk\FilamentImport\Importing\FailedRowsWriter;
use RomanSulzhyk\FilamentImport\Reading\XlsxReader;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AssetFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const string PRODUCT_KEY = 'AAAAA-BBBBB-CCCCC-DDDDD-EEEEE';

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    public function test_mac_addresses_are_normalized_independently_and_shared_docks_are_allowed(): void
    {
        $asset = Asset::factory()->withNetworkDetails()->create([
            'mac_address_lan' => 'aa-bb-cc-dd-ee-01', 'mac_address_wlan' => 'aa:bb:cc:dd:ee:02', 'mac_address_dock' => 'aa-bb-cc-dd-ee-03',
        ]);
        Asset::factory()->create(['mac_address_dock' => 'aa:bb:cc:dd:ee:03']);

        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'mac_address_lan' => 'AA:BB:CC:DD:EE:01', 'mac_address_wlan' => 'AA:BB:CC:DD:EE:02', 'mac_address_dock' => 'AA:BB:CC:DD:EE:03']);
        $this->assertDatabaseCount('assets', 2);
    }

    public function test_product_keys_are_encrypted_hidden_and_excluded_from_audits_and_survive_other_updates(): void
    {
        $asset = Asset::factory()->withWindowsProductKey()->create();
        $stored = DB::table('assets')->where('id', $asset->id)->value('windows_product_key');

        $this->assertNotSame(self::PRODUCT_KEY, $stored);
        $this->assertSame(self::PRODUCT_KEY, Crypt::decryptString($stored));
        $this->assertArrayNotHasKey('windows_product_key', $asset->toArray());

        $asset->update(['name' => 'Neuer Gerätename']);
        $this->assertSame(self::PRODUCT_KEY, $asset->fresh()->windows_product_key);
        $asset->update(['windows_product_key' => 'FFFFF-GGGGG-HHHHH-IIIII-JJJJJ']);
        $logs = Activity::forSubject($asset)->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertArrayNotHasKey('windows_product_key', $log->properties->get('attributes', []));
            $this->assertArrayNotHasKey('windows_product_key', $log->properties->get('old', []));
            $this->assertStringNotContainsString(self::PRODUCT_KEY, $log->properties->toJson());
        }
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_network_or_license_values_are_rejected_without_creating_an_asset(string $field, string $value): void
    {
        try {
            Asset::factory()->create([$field => $value]);
            $this->fail('Invalid asset field accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
        $this->assertDatabaseCount('assets', 0);
    }

    public static function invalidFields(): array
    {
        return [
            'LAN' => ['mac_address_lan', 'not-a-mac'],
            'WLAN' => ['mac_address_wlan', '00:11:22:33:44:ZZ'],
            'Dock' => ['mac_address_dock', '00:11:22:33:44'],
            'network name length' => ['network_name', str_repeat('a', 256)],
            'accessories length' => ['included_accessories', str_repeat('a', 10001)],
            'product key format' => ['windows_product_key', 'NOT-A-PRODUCT-KEY'],
        ];
    }

    public function test_asset_form_reuses_identity_and_assignment_fields_and_saves_the_new_optional_fields(): void
    {
        $this->signIn();

        Livewire::test(CreateAsset::class)->fillForm([
            'asset_tag' => 'AST-FIELDS', 'name' => 'Arbeitsplatz', 'model' => 'Notebook', 'category' => 'client', 'serial_number' => 'SERIAL-1',
            'department' => 'IT', 'assigned_to' => 'Testperson', 'status' => 'in_stock',
            'network_name' => 'CLIENT-01', 'mac_address_lan' => 'aa-bb-cc-dd-ee-01', 'mac_address_wlan' => 'aa:bb:cc:dd:ee:02', 'mac_address_dock' => 'aa:bb:cc:dd:ee:03',
            'included_accessories' => 'Netzteil, Dockingstation', 'windows_product_key' => self::PRODUCT_KEY,
        ])->call('create')->assertHasNoFormErrors();

        $asset = Asset::query()->sole();
        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'model' => 'Notebook', 'category' => 'client', 'serial_number' => 'SERIAL-1', 'department' => 'IT', 'assigned_to' => 'Testperson', 'status' => 'in_stock', 'network_name' => 'CLIENT-01', 'mac_address_lan' => 'AA:BB:CC:DD:EE:01', 'included_accessories' => 'Netzteil, Dockingstation']);
        $this->assertSame(self::PRODUCT_KEY, $asset->windows_product_key);
    }

    public function test_blank_product_key_on_edit_preserves_the_saved_key_and_other_network_fields(): void
    {
        $asset = Asset::factory()->withNetworkDetails()->withWindowsProductKey()->create();
        $this->signIn();

        Livewire::test(EditAsset::class, ['record' => $asset->id])
            ->assertFormSet(['windows_product_key' => null])->assertDontSee(self::PRODUCT_KEY)
            ->fillForm(['name' => 'Geänderter Anzeigename'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(self::PRODUCT_KEY, $asset->fresh()->windows_product_key);
        $this->assertSame($asset->network_name, $asset->fresh()->network_name);
    }

    public function test_product_keys_are_neither_listed_nor_searchable(): void
    {
        $asset = Asset::factory()->withWindowsProductKey()->create();
        $this->signIn();

        Livewire::test(ListAssets::class)->assertOk()->assertCanSeeTableRecords([$asset])->assertDontSee(self::PRODUCT_KEY)
            ->searchTable(self::PRODUCT_KEY)->assertCanNotSeeTableRecords([$asset]);
    }

    public function test_product_key_is_masked_on_details_and_only_revealed_after_an_authorized_action(): void
    {
        $asset = Asset::factory()->withWindowsProductKey()->create();
        $user = $this->signIn(['ViewAny:Asset', 'View:Asset']);
        $page = Livewire::test(ViewAsset::class, ['record' => $asset->id])->assertOk()->assertDontSee(self::PRODUCT_KEY);
        $action = TestAction::make('showWindowsProductKey')->schemaComponent('windows_product_key', 'infolist');

        $page->mountAction($action)->assertActionMounted($action)
            ->assertActionDataSet(['key' => self::PRODUCT_KEY]);
        $page->unmountAction();
        $user->revokePermissionTo('View:Asset');
        $page->mountAction($action)->assertForbidden()->assertDontSee(self::PRODUCT_KEY);
    }

    #[DataProvider('formats')]
    public function test_screenshot_headers_are_mapped_to_existing_and_new_fields_in_csv_and_excel(string $format): void
    {
        $this->signIn();
        $headers = ['Inventarkennzeichen', 'Gerätename', 'Modell', 'Type', 'Seriennummer', 'MAC Adresse LAN', 'MAC Adresse WLAN', 'MAC Adresse Dock', 'Netzwerkname', 'Abteilung', 'Mitarbeiter', 'Ausgeliefert mit', 'Windows Product Key', 'Status'];
        $values = ['AST-IMPORT-FIELDS', 'Anzeigename', 'Notebook', 'Client / Notebook', 'SN-IMPORT', 'aa-bb-cc-dd-ee-01', 'aa:bb:cc:dd:ee:02', 'aa:bb:cc:dd:ee:03', 'CLIENT-02', 'IT', 'Testperson', 'Netzteil', self::PRODUCT_KEY, 'Auf Lager'];
        $path = tempnam(sys_get_temp_dir(), 'asset-fields-');
        try {
            if ($format === 'xlsx') {
                $writer = new Writer;
                $writer->openToFile($path);
                $writer->addRow(Row::fromValues($headers));
                $writer->addRow(Row::fromValues($values));
                $writer->close();
            } else {
                $handle = fopen($path, 'w');
                fputcsv($handle, $headers, ',', '"', '');
                fputcsv($handle, $values, ',', '"', '');
                fclose($handle);
            }
            $file = UploadedFile::fake()->createWithContent('assets.'.$format, file_get_contents($path));

            Livewire::test(ListAssets::class)->mountAction('excelImport')->fillForm(['file' => $file])
                ->callMountedAction()->assertHasNoFormErrors();

            $asset = Asset::query()->sole();
            $this->assertDatabaseHas('assets', ['id' => $asset->id, 'model' => 'Notebook', 'category' => 'client', 'serial_number' => 'SN-IMPORT', 'network_name' => 'CLIENT-02', 'department' => 'IT', 'assigned_to' => 'Testperson', 'included_accessories' => 'Netzteil', 'status' => 'in_stock', 'mac_address_lan' => 'AA:BB:CC:DD:EE:01', 'mac_address_wlan' => 'AA:BB:CC:DD:EE:02', 'mac_address_dock' => 'AA:BB:CC:DD:EE:03']);
            $this->assertSame(self::PRODUCT_KEY, $asset->windows_product_key);
        } finally {
            unlink($path);
        }
    }

    public static function formats(): array
    {
        return ['CSV' => ['csv'], 'Excel' => ['xlsx']];
    }

    #[DataProvider('preservedKeyImports')]
    public function test_blank_or_unmapped_product_key_import_preserves_an_existing_key(bool $includeKeyColumn): void
    {
        $asset = Asset::factory()->withWindowsProductKey()->create(['asset_tag' => 'AST-KEEP-KEY']);
        $this->signIn();
        $contents = $includeKeyColumn
            ? "Inventarkennzeichen,Gerätename,Windows Product Key\nAST-KEEP-KEY,Neuer Name,\n"
            : "Inventarkennzeichen,Gerätename\nAST-KEEP-KEY,Neuer Name\n";
        $file = UploadedFile::fake()->createWithContent('assets.csv', $contents);

        Livewire::test(ListAssets::class)->mountAction('excelImport')->fillForm(['file' => $file])->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(self::PRODUCT_KEY, $asset->fresh()->windows_product_key);
        $this->assertSame('Neuer Name', $asset->fresh()->name);
    }

    public static function preservedKeyImports(): array
    {
        return ['blank column' => [true], 'unmapped column' => [false]];
    }

    #[DataProvider('keyHeaders')]
    public function test_failed_import_reports_mask_mapped_and_unmapped_product_key_columns(string $header, bool $mapped): void
    {
        Storage::fake(FailedRowsWriter::disk());
        $this->signIn();
        $file = UploadedFile::fake()->createWithContent('assets.csv', "Inventarkennzeichen,Gerätename,MAC Adresse LAN,{$header}\nAST-BAD,Testgerät,invalid,".self::PRODUCT_KEY."\n");
        $map = ['asset_tag' => 'Inventarkennzeichen', 'name' => 'Gerätename', 'mac_address_lan' => 'MAC Adresse LAN', 'windows_product_key' => $mapped ? $header : null];

        Livewire::test(ListAssets::class)->mountAction('excelImport')->fillForm(['file' => $file, 'columnMap' => $map])->callMountedAction()->assertHasNoFormErrors();

        $reports = Storage::disk(FailedRowsWriter::disk())->files(FailedRowsWriter::directory());
        $this->assertCount(1, $reports);
        $rows = iterator_to_array((new XlsxReader(Storage::disk(FailedRowsWriter::disk())->path($reports[0])))->rows());
        $this->assertSame('[protected]', array_values($rows)[0][$header]);
        $this->assertDatabaseCount('assets', 0);
    }

    public static function keyHeaders(): array
    {
        return ['custom mapped column' => ['Lizenzdaten', true], 'unmapped screenshot column' => ['Windows Product Key', false]];
    }

    private function signIn(?array $permissions = null): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($permissions === null ? 'super_admin' : 'panel_user', 'web'));
        foreach ($permissions ?? [] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);

        return $user;
    }
}
