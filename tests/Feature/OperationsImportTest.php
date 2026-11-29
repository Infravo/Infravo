<?php

namespace Tests\Feature;

use App\Filament\Imports\AssetImporter;
use App\Filament\Imports\BudgetLineImporter;
use App\Filament\Imports\ContractImporter;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Role;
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
use RomanSulzhyk\FilamentImport\Reading\ReaderFactory;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OperationsImportTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }parent::tearDown();
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($u);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $u;
    }

    private function file(string $format, array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'operations-import-');
        $this->files[] = $path;
        if ($format === 'xlsx') {
            $writer = new Writer;
            $writer->openToFile($path);
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }$writer->close();
        } else {
            $handle = fopen($path, 'w');
            foreach ($rows as $row) {
                fputcsv($handle, $row, ',', '"', '');
            }fclose($handle);
        }

        return $path;
    }

    private function runImport(string $class, string $format, array $rows, User $user, array $options = []): ImportResult
    {
        $headers = $rows[0];
        $map = array_combine($headers, $headers);

        return (new ImportRunner(ReaderFactory::make($this->file($format, $rows), 'operations.'.$format), $class, $map, $options))->run(['user_id' => $user->id]);
    }

    #[DataProvider('formats')]
    public function test_inventory_import_upserts_by_asset_tag_and_ignores_unmapped_ids(string $format): void
    {
        $user = $this->admin();
        $header = ['asset_tag', 'name', 'purchase_cost_eur', 'status', 'id', 'ip_address_id'];
        $first = $this->runImport(AssetImporter::class, $format, [$header, ['AST-1', 'Test Client', '19.99', 'Im Einsatz', '999999', '999999']], $user);
        $this->assertSame(1, $first->created);
        $this->assertSame(0, $first->failed());
        $asset = Asset::query()->sole();
        $this->assertSame(1999, $asset->purchase_cost_cents);
        $this->assertNull($asset->ip_address_id);
        $second = $this->runImport(AssetImporter::class, $format, [$header, ['AST-1', 'Client geändert', '21.05', 'In Reparatur', '999999', '999999']], $user);
        $this->assertSame(1, $second->updated);
        $this->assertDatabaseCount('assets', 1);
        $this->assertSame(2105, $asset->fresh()->purchase_cost_cents);
        $this->assertSame('repair', $asset->fresh()->status);
        $this->assertSame($user->id, Activity::forSubject($asset)->forEvent('updated')->sole()->causer_id);
    }

    public static function formats(): array
    {
        return [['csv'], ['xlsx']];
    }

    public function test_bad_import_rows_fail_without_overwriting_a_valid_inventory_record(): void
    {
        $asset = Asset::factory()->create(['asset_tag' => 'AST-1', 'name' => 'Unverändert']);
        $user = $this->admin();
        $result = $this->runImport(AssetImporter::class, 'csv', [['asset_tag', 'name', 'purchase_cost_eur'], ['AST-1', 'Bad', '1.001'], ['AST-2', 'Gut', '29,99']], $user);
        $this->assertSame(1, $result->failed());
        $this->assertSame(1, $result->created);
        $this->assertSame('Unverändert', $asset->fresh()->name);
    }

    public function test_contract_import_uses_a_stable_number_and_validates_lifecycle(): void
    {
        $user = $this->admin();
        $headers = ['contract_number', 'name', 'provider', 'starts_on', 'ends_on', 'amount_eur', 'billing_interval'];
        $result = $this->runImport(ContractImporter::class, 'csv', [$headers, ['CTR-1', 'Test', 'Testanbieter', '2026-01-01', '2026-12-31', '19.99', 'Monatlich'], ['CTR-2', 'Bad', 'Testanbieter', '2026-08-01', '2026-01-01', '19.99', 'Monatlich']], $user);
        $this->assertSame(1, $result->created);
        $this->assertSame(1, $result->failed());
        $this->assertDatabaseHas('contracts', ['contract_number' => 'CTR-1', 'amount_cents' => 1999]);
        $this->assertDatabaseCount('budget_expenses', 0);
    }

    public function test_budget_line_import_is_bound_to_the_selected_budget_and_cannot_move_existing_positions(): void
    {
        $first = Budget::factory()->create(['year' => 2026]);
        $second = Budget::factory()->create(['year' => 2027]);
        $existing = BudgetLine::factory()->for($second)->create(['code' => 'P1', 'name' => 'Unverändert']);
        $user = $this->admin();
        $result = $this->runImport(BudgetLineImporter::class, 'csv', [['code', 'name', 'planned_eur', 'budget_id', 'contract_id'], ['P1', 'Neue Position', '1234.56', $second->id, 999999]], $user, ['budget_id' => $first->id]);
        $this->assertSame(1, $result->created);
        $this->assertSame(0, $result->failed());
        $this->assertSame('Unverändert', $existing->fresh()->name);
        $this->assertDatabaseHas('budget_lines', ['budget_id' => $first->id, 'code' => 'P1', 'planned_cents' => 123456, 'contract_id' => null]);
    }

    public function test_revoked_import_permission_is_rechecked_for_rows_and_the_livewire_action(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Asset', 'View:Asset', 'Create:Asset', 'Update:Asset', 'Import:Asset'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $page = Livewire::test(ListAssets::class)->mountAction('excelImport');
        $user->revokePermissionTo('Import:Asset');
        $result = $this->runImport(AssetImporter::class, 'csv', [['asset_tag', 'name'], ['AST-X', 'Forbidden']], $user);
        $this->assertSame(1, $result->failed());
        $this->assertDatabaseCount('assets', 0);
        $page->callMountedAction()->assertHasNoFormErrors()->unmountAction()->assertActionDisabled('excelImport');
        $this->assertDatabaseCount('assets', 0);
    }

    public function test_native_csv_upload_action_runs_mapping_and_persists_an_inventory_record(): void
    {
        $this->admin();
        $file = UploadedFile::fake()->createWithContent('assets.csv', "Asset tag,Device name\nAST-NATIVE,Test Client\n");
        Livewire::test(ListAssets::class)->mountAction('excelImport')->fillForm(['file' => $file, 'columnMap' => ['asset_tag' => 'Asset tag', 'name' => 'Device name']])->callMountedAction()->assertHasNoFormErrors();
        $this->assertDatabaseHas('assets', ['asset_tag' => 'AST-NATIVE', 'name' => 'Test Client', 'creation_source' => 'import']);
    }
}
