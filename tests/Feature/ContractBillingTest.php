<?php

namespace Tests\Feature;

use App\ContractBilling;
use App\DashboardMetrics;
use App\Filament\ContractBillingActions;
use App\Filament\Resources\Contracts\Pages\EditContract;
use App\Filament\Resources\Contracts\Pages\ViewContract;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\ContractCharge;
use App\Models\ContractRate;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContractBillingTest extends TestCase
{
    use RefreshDatabase;

    private function line(array $contractAttributes = [], int $year = 2026): BudgetLine
    {
        $contract = Contract::factory()->create([...$contractAttributes, 'automatic_expenses' => true,
            'billing_anchor_on' => $contractAttributes['billing_anchor_on'] ?? $contractAttributes['starts_on'] ?? '2026-01-01']);

        return BudgetLine::factory()->for($contract)->for(Budget::factory()->state(['year' => $year]))->create(['planned_cents' => 60000]);
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    public function test_due_periods_create_expected_expenses_once_and_do_not_increase_actual_totals(): void
    {
        $line = $this->line(['amount_cents' => 2500]);
        $billing = app(ContractBilling::class);

        $this->assertSame(3, $billing->synchronize($line, CarbonImmutable::parse('2026-03-01')));
        $this->assertSame(0, $billing->synchronize($line, CarbonImmutable::parse('2026-03-01')));

        $this->assertDatabaseCount('contract_charges', 12);
        $this->assertDatabaseCount('budget_expenses', 3);
        $this->assertSame(0, $line->actualCents());
        $this->assertSame(30000, $line->expectedCents());
        $this->assertSame(30000, $line->forecastCents());
        $this->assertSame(0, $line->budget->actualCents());
        $this->assertSame(30000, $line->budget->forecastCents());
        $this->assertDatabaseHas('budget_expenses', ['spent_on' => '2026-03-01', 'status' => 'expected', 'paid_on' => null]);
    }

    public function test_confirmation_replaces_the_estimate_instead_of_counting_the_period_twice(): void
    {
        $line = $this->line(['amount_cents' => 2500]);
        app(ContractBilling::class)->synchronize($line, CarbonImmutable::parse('2026-01-01'));
        $admin = $this->administrator();
        $expense = BudgetExpense::sole();

        $expense->update(['amount_cents' => 2375, 'status' => 'confirmed']);
        app(ContractBilling::class)->synchronize($line, CarbonImmutable::parse('2026-01-01'));

        $this->assertSame(2375, $line->actualCents());
        $this->assertSame(27500, $line->expectedCents());
        $this->assertSame(29875, $line->forecastCents());
        $this->assertSame($admin->id, $expense->fresh()->confirmed_by_id);
        $this->assertNotNull($expense->fresh()->confirmed_at);
        $this->assertNull($expense->fresh()->paid_on);
        $this->assertSame(2375, $expense->fresh()->amount_cents);
        $this->assertSame(2500, $expense->charge->expected_cents);
    }

    public function test_preloaded_budget_figures_match_the_individual_calculations_without_extra_queries(): void
    {
        $line = $this->line(['amount_cents' => 2500]);
        app(ContractBilling::class)->synchronize($line, CarbonImmutable::parse('2026-03-01'));
        $this->administrator();
        BudgetExpense::query()->orderBy('spent_on')->first()->update(['amount_cents' => 2375, 'status' => 'confirmed']);
        BudgetExpense::query()->orderBy('spent_on')->skip(1)->first()->update(['status' => 'cancelled']);
        $other = BudgetLine::factory()->for($line->budget)->create(['planned_cents' => 5000]);
        BudgetExpense::factory()->for($other, 'line')->create(['amount_cents' => 4000]);
        BudgetExpense::factory()->for($other, 'line')->create(['amount_cents' => 1500, 'kind' => 'credit']);
        BudgetExpense::factory()->for($other, 'line')->create(['amount_cents' => 700, 'status' => 'expected']);
        BudgetExpense::factory()->for($other, 'line')->create(['amount_cents' => 200, 'status' => 'expected', 'kind' => 'credit']);
        $figures = fn ($record): array => [$record->actualCents(), $record->expectedCents(), $record->forecastCents(), $record->remainingCents()];

        $expected = [
            'budget' => $figures(Budget::find($line->budget_id)) + ['planned' => Budget::find($line->budget_id)->plannedCents()],
            $line->id => $figures(BudgetLine::find($line->id)),
            $other->id => $figures(BudgetLine::find($other->id)),
        ];
        $budget = Budget::query()->withFigures()->find($line->budget_id);
        $lines = BudgetLine::query()->withFigures()->get()->keyBy('id');
        DB::enableQueryLog();
        $actual = [
            'budget' => $figures($budget) + ['planned' => $budget->plannedCents()],
            $line->id => $figures($lines[$line->id]),
            $other->id => $figures($lines[$other->id]),
        ];

        $this->assertSame([], DB::getQueryLog());
        $this->assertSame($expected, $actual);
        $this->assertSame([2375, 25000, 27375, 57625], $actual[$line->id]);
        $this->assertSame([2500, 500, 3000, 2500], $actual[$other->id]);
    }

    #[DataProvider('intervals')]
    public function test_schedule_handles_supported_intervals(string $interval, int $count, string $last): void
    {
        $line = $this->line(['billing_interval' => $interval, 'amount_cents' => 1000]);

        app(ContractBilling::class)->synchronize($line, CarbonImmutable::parse('2026-12-31'));

        $this->assertDatabaseCount('contract_charges', $count);
        $this->assertDatabaseCount('budget_expenses', $count);
        $this->assertSame($last, ContractCharge::orderByDesc('period_start')->first()->period_start);
        $this->assertSame($count * 1000, $line->forecastCents());
    }

    public static function intervals(): array
    {
        return ['monthly' => ['monthly', 12, '2026-12-01'], 'quarterly' => ['quarterly', 4, '2026-10-01'],
            'yearly' => ['yearly', 1, '2026-01-01'], 'once' => ['once', 1, '2026-01-01']];
    }

    public function test_month_end_anchor_does_not_drift_and_handles_leap_years(): void
    {
        $line = $this->line(['starts_on' => '2024-01-31'], 2024);

        app(ContractBilling::class)->synchronize($line, CarbonImmutable::parse('2024-03-31'));

        $this->assertSame(['2024-01-31', '2024-02-29', '2024-03-31'], BudgetExpense::orderBy('spent_on')->pluck('spent_on')->all());
    }

    public function test_arrears_falls_due_in_the_following_year_but_keeps_the_service_year_budget(): void
    {
        $line = $this->line(['starts_on' => '2026-12-01', 'payment_timing' => 'arrears', 'payment_offset_days' => 14]);
        $billing = app(ContractBilling::class);

        $this->assertSame(0, $billing->synchronize($line, CarbonImmutable::parse('2027-01-14')));
        $this->assertSame(1, $billing->synchronize($line, CarbonImmutable::parse('2027-01-15')));

        $this->assertDatabaseHas('budget_expenses', ['budget_line_id' => $line->id, 'spent_on' => '2026-12-01', 'due_on' => '2027-01-15']);
    }

    public function test_termination_keeps_charges_until_the_contract_end_and_cancels_future_expectations(): void
    {
        $line = $this->line(['amount_cents' => 2500]);
        $billing = app(ContractBilling::class);
        $billing->synchronize($line, CarbonImmutable::parse('2026-06-01'));
        $line->contract->update(['status' => 'cancelled', 'ends_on' => '2026-03-31']);

        $billing->synchronize($line, CarbonImmutable::parse('2026-06-01'));

        $this->assertSame(3, $line->charges()->where('status', 'scheduled')->count());
        $this->assertSame(3, $line->expenses()->where('status', 'cancelled')->count());
        $this->assertSame(7500, $line->expectedCents());
    }

    public function test_draft_or_disabled_contracts_do_not_create_expenses(): void
    {
        $line = $this->line(['status' => 'draft']);
        app(ContractBilling::class)->synchronize($line);
        $line->contract->update(['status' => 'active', 'automatic_expenses' => false]);

        app(ContractBilling::class)->synchronize($line);

        $this->assertDatabaseCount('contract_charges', 0);
        $this->assertDatabaseCount('budget_expenses', 0);
    }

    public function test_license_price_versions_change_future_periods_and_preserve_confirmed_history(): void
    {
        $line = $this->line(['amount_cents' => 2500]);
        $billing = app(ContractBilling::class);
        $billing->synchronize($line, CarbonImmutable::parse('2026-01-01'));
        BudgetExpense::sole()->update(['status' => 'confirmed']);
        ContractRate::factory()->for($line->contract)->create(['effective_on' => '2026-02-01', 'cost_model' => 'per_seat', 'base_cents' => 1000, 'unit_cents' => 200, 'quantity' => 10]);

        $billing->synchronize($line, CarbonImmutable::parse('2026-02-01'));

        $this->assertDatabaseHas('contract_charges', ['period_start' => '2026-01-01', 'expected_cents' => 2500]);
        $this->assertDatabaseHas('budget_expenses', ['spent_on' => '2026-02-01', 'amount_cents' => 3000, 'status' => 'expected']);
        $this->assertSame(35500, $line->forecastCents());
        $this->assertSame(35500, $line->contract->plannedCostForYear(2026));
    }

    public function test_cancelled_periods_are_not_recreated_by_the_next_job(): void
    {
        $line = $this->line();
        $billing = app(ContractBilling::class);
        $billing->synchronize($line, CarbonImmutable::parse('2026-01-01'));
        BudgetExpense::sole()->update(['status' => 'cancelled']);

        $billing->synchronize($line, CarbonImmutable::parse('2026-01-01'));

        $this->assertDatabaseCount('budget_expenses', 1);
        $this->assertSame(11 * 2999, $line->expectedCents());
        $this->assertDatabaseHas('budget_expenses', ['status' => 'cancelled']);
    }

    public function test_command_catches_up_missed_periods_without_duplicate_expenses(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-01 10:00:00'));
        $this->line();

        $this->artisan('contracts:sync-charges')->assertSuccessful();
        $this->artisan('contracts:sync-charges')->assertSuccessful();

        $this->assertDatabaseCount('budget_expenses', 3);
    }

    public function test_existing_manual_expenses_still_count_as_confirmed_and_dashboard_excludes_expectations(): void
    {
        $line = $this->line(['amount_cents' => 2500]);
        BudgetExpense::factory()->for($line, 'line')->create(['amount_cents' => 1000]);
        app(ContractBilling::class)->synchronize($line, CarbonImmutable::parse('2026-01-01'));
        $this->administrator();
        $this->travelTo(CarbonImmutable::parse('2026-01-01'));

        $metrics = app(DashboardMetrics::class)->budget();

        $this->assertSame(1000, $metrics['actual']);
        $this->assertSame(30000, $metrics['expected']);
        $this->assertSame(31000, $metrics['forecast']);
        $this->assertSame(1, $metrics['recordCount']);
    }

    public function test_generated_expenses_cannot_be_deleted_or_moved_to_an_unrelated_period(): void
    {
        $line = $this->line();
        app(ContractBilling::class)->synchronize($line, CarbonImmutable::parse('2026-01-01'));
        $expense = BudgetExpense::sole();

        try {
            $expense->delete();
            $this->fail('Generated expense was deleted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        try {
            $expense->update(['spent_on' => '2026-01-02']);
            $this->fail('Generated expense was moved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('spent_on', $exception->errors());
        }
        $this->assertDatabaseHas('budget_expenses', ['id' => $expense->id, 'spent_on' => '2026-01-01']);
    }

    public function test_contract_actions_create_a_budget_plan_and_disable_future_expected_costs(): void
    {
        $this->administrator();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $contract = Contract::factory()->create(['starts_on' => '2026-01-01', 'billing_anchor_on' => '2026-01-01', 'automatic_expenses' => true, 'amount_cents' => 1000]);
        $budget = Budget::factory()->create(['year' => 2026, 'amount_basis' => 'net']);
        Livewire::test(ViewContract::class, ['record' => $contract->id])
            ->mountAction('createContractBudget')->setActionData(['budget_id' => $budget->id, 'code' => 'SUB-2026'])
            ->assertActionDataSet(['budget_id' => $budget->id, 'code' => 'SUB-2026'])->callMountedAction()->assertHasNoActionErrors();

        $line = BudgetLine::sole();
        $this->assertSame(12000, $line->planned_cents);
        $this->assertSame(12000, $line->expectedCents());
        Livewire::test(EditContract::class, ['record' => $contract->id])
            ->fillForm(['automatic_expenses' => false])->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, $line->expectedCents());
        $this->assertSame(0, $line->actualCents());
    }

    public function test_hardware_license_contracts_can_be_saved_and_plan_into_the_hardware_budget_category(): void
    {
        $this->administrator();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $contract = Contract::factory()->create(['type' => 'hardware_license', 'starts_on' => '2026-01-01', 'billing_anchor_on' => '2026-01-01', 'amount_cents' => 1000]);
        $budget = Budget::factory()->create(['year' => 2026, 'amount_basis' => 'net']);

        $this->assertSame('Hardware license', Contract::TYPES[$contract->type]);
        Livewire::test(ViewContract::class, ['record' => $contract->id])
            ->mountAction('createContractBudget')->setActionData(['budget_id' => $budget->id, 'code' => 'HWL-2026'])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame('hardware', BudgetLine::sole()->category);
    }

    public function test_read_only_contract_users_cannot_generate_budget_expenses_through_an_action(): void
    {
        $line = $this->line();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);
        $this->expectException(AuthorizationException::class);

        ContractBillingActions::synchronize($line->contract);
    }
}
