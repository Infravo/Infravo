<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\BudgetExpenses\Pages\CreateBudgetExpense;
use App\Filament\Resources\BudgetExpenses\Pages\EditBudgetExpense;
use App\Filament\Resources\BudgetLines\Pages\CreateBudgetLine;
use App\Filament\Resources\BudgetLines\Pages\EditBudgetLine;
use App\Filament\Resources\Budgets\Pages\CreateBudget;
use App\Filament\Resources\Budgets\Pages\EditBudget;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\Contracts\Pages\CreateContract;
use App\Filament\Resources\Contracts\Pages\EditContract;
use App\Locales;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OperationsResourcesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function user(array $permissions = []): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($permissions as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);

        return $user;
    }

    #[DataProvider('resourceTypes')]
    public function test_baseline_users_cannot_access_new_resources(string $model, string $plural): void
    {
        $this->user();
        $this->get('/app/'.$plural)->assertForbidden();
        $this->get('/app/'.$plural.'/create')->assertForbidden();
    }

    public static function resourceTypes(): array
    {
        return [[Asset::class, 'assets'], [Contract::class, 'contracts'], [Budget::class, 'budgets'], [BudgetLine::class, 'budget-lines'], [BudgetExpense::class, 'budget-expenses']];
    }

    #[DataProvider('assetAbilities')]
    public function test_asset_policy_requires_the_specific_permission(string $ability, string $permission): void
    {
        $asset = Asset::factory()->create();
        $user = $this->user(['ViewAny:Asset', 'View:Asset']);
        $subject = in_array($ability, ['create', 'import'], true) ? Asset::class : $asset;
        $this->assertFalse(Gate::allows($ability, $subject));
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        if ($ability === 'import') {
            foreach (['Create:Asset', 'Update:Asset'] as $extra) {
                $user->givePermissionTo(Permission::findOrCreate($extra, 'web'));
            }
        }
        if (in_array($ability, ['uploadAttachment', 'deleteAttachment'], true)) {
            $user->givePermissionTo(Permission::findOrCreate('Update:Asset', 'web'));
        }
        $this->assertTrue(Gate::allows($ability, $subject));
    }

    public static function assetAbilities(): array
    {
        return [['create', 'Create:Asset'], ['update', 'Update:Asset'], ['delete', 'Delete:Asset'], ['import', 'Import:Asset'], ['uploadAttachment', 'UploadAttachment:Asset'], ['deleteAttachment', 'DeleteAttachment:Asset']];
    }

    public function test_child_financial_rights_do_not_disclose_parent_budgets_without_parent_read_rights(): void
    {
        $this->user(['ViewAny:BudgetLine', 'View:BudgetLine', 'Create:BudgetLine', 'ViewAny:BudgetExpense', 'View:BudgetExpense']);
        $this->get('/app/budget-lines')->assertForbidden();
        $this->get('/app/budget-expenses')->assertForbidden();
    }

    public function test_admin_creates_and_updates_inventory_through_native_pages_with_an_audit(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        Livewire::test(CreateAsset::class)->fillForm([
            'asset_tag' => 'AST-TEST', 'name' => 'Test Notebook', 'category' => 'client', 'status' => 'in_use', 'purchase_cost_eur' => '1234,56',
        ])->call('create')->assertHasNoFormErrors();
        $asset = Asset::query()->sole();
        $this->assertSame(123456, $asset->purchase_cost_cents);
        Livewire::test(EditAsset::class, ['record' => $asset->id])->fillForm(['name' => 'Neuer Name'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Neuer Name', $asset->fresh()->name);
        $this->assertSame($admin->id, Activity::forSubject($asset)->forEvent('updated')->sole()->causer_id);
    }

    public function test_native_finance_pages_create_budget_position_and_actual_payment_without_changing_plan(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        Livewire::test(CreateBudget::class)->fillForm(['year' => 2026, 'name' => 'Test-Budget'])->call('create')->assertHasNoFormErrors();
        $budget = Budget::query()->sole();
        Livewire::test(CreateBudgetLine::class)->fillForm(['budget_id' => $budget->id, 'code' => 'POS-1', 'name' => 'Licenses', 'category' => 'software', 'planned_eur' => '1000,00'])->call('create')->assertHasNoFormErrors();
        $line = BudgetLine::query()->sole();
        Livewire::test(CreateBudgetExpense::class)->fillForm(['budget_line_id' => $line->id, 'name' => 'Lizenzzahlung', 'spent_on' => '2026-06-01', 'amount_eur' => '19,99'])->call('create')->assertHasNoFormErrors();
        $this->assertSame(100000, $budget->plannedCents());
        $this->assertSame(1999, $budget->actualCents());
        $this->get('/app/budgets/'.$budget->id)->assertOk()->assertSee('€980.01');
    }

    public function test_year_picker_preserves_integer_year_on_edit_and_rejects_out_of_range_years(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        $budget = Budget::factory()->create(['year' => 2026]);

        $page = Livewire::test(EditBudget::class, ['record' => $budget->id])->assertFormSet(['year' => '2026'])
            ->fillForm(['name' => 'Budget bleibt im Geschäftsjahr'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(2026, $budget->fresh()->year);
        $page->fillForm(['year' => '2101'])->call('save')->assertHasFormErrors(['year']);
        $this->assertSame(2026, $budget->fresh()->year);
    }

    public function test_zero_money_and_optional_empty_costs_remain_distinct_after_editing(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        $asset = Asset::factory()->create(['purchase_cost_cents' => 0]);

        $page = Livewire::test(EditAsset::class, ['record' => $asset->id])->assertFormSet(['purchase_cost_eur' => '0.00'])
            ->fillForm(['name' => 'Kostenloses Gerät'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(0, $asset->fresh()->purchase_cost_cents);
        $page->fillForm(['purchase_cost_eur' => null])->call('save')->assertHasNoFormErrors();
        $this->assertNull($asset->fresh()->purchase_cost_cents);
    }

    public function test_contract_page_validates_and_stores_lifecycle_and_exact_interval_amount(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        Livewire::test(CreateContract::class)->fillForm(['contract_number' => 'CTR-T', 'name' => 'Test-Abo', 'provider' => 'Testanbieter', 'type' => 'subscription', 'status' => 'active', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'notice_months' => 1, 'renewal_months' => 12, 'billing_interval' => 'monthly', 'amount_eur' => '29,99'])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('contracts', ['contract_number' => 'CTR-T', 'amount_cents' => 2999, 'notice_due_on' => '2026-11-30']);
        $this->assertDatabaseCount('budget_expenses', 0);
    }

    public function test_open_ended_mobile_contract_stores_and_shows_its_minimum_term(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        Livewire::test(CreateContract::class)->fillForm(['contract_number' => 'MOB-1', 'name' => 'Diensthandy', 'provider' => 'Mobilfunk AG', 'type' => 'mobile', 'status' => 'active',
            'starts_on' => '2026-01-15', 'minimum_term_ends_on' => '2028-01-14', 'notice_months' => 1, 'renewal_months' => 0, 'billing_interval' => 'monthly', 'amount_eur' => '19,99'])
            ->call('create')->assertHasNoFormErrors();

        $contract = Contract::query()->where('contract_number', 'MOB-1')->sole();
        $this->assertSame(['2028-01-14', null, null], [$contract->minimum_term_ends_on, $contract->ends_on, $contract->notice_due_on]);
        $this->get(ContractResource::getUrl('view', ['record' => $contract]))->assertOk()
            ->assertSee(['Minimum term until', 'Open-ended, minimum term until '.Locales::date(Carbon::parse('2028-01-14'))]);
        Livewire::test(CreateContract::class)->fillForm(['contract_number' => 'MOB-2', 'name' => 'Diensthandy', 'provider' => 'Mobilfunk AG', 'type' => 'mobile', 'status' => 'active',
            'starts_on' => '2026-01-15', 'minimum_term_ends_on' => '2026-01-14', 'notice_months' => 0, 'renewal_months' => 0, 'billing_interval' => 'monthly', 'amount_eur' => '19,99'])
            ->call('create')->assertHasFormErrors(['minimum_term_ends_on']);
    }

    public function test_revoked_update_right_is_checked_on_the_next_livewire_save(): void
    {
        $asset = Asset::factory()->create();
        $user = $this->user(['ViewAny:Asset', 'View:Asset', 'Update:Asset']);
        $page = Livewire::test(EditAsset::class, ['record' => $asset->id])->fillForm(['name' => 'Forbidden']);
        $user->revokePermissionTo('Update:Asset');
        $page->call('save')->assertForbidden();
        $this->assertNotSame('Forbidden', $asset->fresh()->name);
    }

    #[DataProvider('moneyEditors')]
    public function test_editing_a_name_preserves_the_prefilled_exact_money_amount(string $model, string $page, string $input, string $column): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        $record = $model::factory()->create([$column => 123456]);
        Livewire::test($page, ['record' => $record->id])->assertFormSet([$input => '1234.56'])
            ->fillForm(['name' => 'Geänderte Bezeichnung'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Geänderte Bezeichnung', $record->fresh()->name);
        $this->assertSame(123456, $record->fresh()->{$column});
    }

    public static function moneyEditors(): array
    {
        return [
            [Asset::class, EditAsset::class, 'purchase_cost_eur', 'purchase_cost_cents'],
            [Contract::class, EditContract::class, 'amount_eur', 'amount_cents'],
            [BudgetLine::class, EditBudgetLine::class, 'planned_eur', 'planned_cents'],
            [BudgetExpense::class, EditBudgetExpense::class, 'amount_eur', 'amount_cents'],
        ];
    }

    public function test_asset_editor_cannot_forge_a_reference_to_an_ip_without_ip_read_permission(): void
    {
        $asset = Asset::factory()->create();
        $ip = IpAddress::factory()->create();
        $this->user(['ViewAny:Asset', 'View:Asset', 'Update:Asset']);
        try {
            $asset->update(['ip_address_id' => $ip->id]);
            $this->fail('Unauthorized relation accepted');
        } catch (AuthorizationException) {
            $this->assertNull($asset->fresh()->ip_address_id);
        }
    }

    public function test_free_text_is_escaped_on_the_inventory_detail_page(): void
    {
        $asset = Asset::factory()->create(['name' => '<script>alert(1)</script>', 'note' => '<img src=x onerror=alert(2)>']);
        $this->user(['ViewAny:Asset', 'View:Asset']);
        $this->get('/app/assets/'.$asset->id)->assertOk()->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<img src=x onerror=alert(2)>', false);
    }
}
