<?php

namespace Tests\Feature;

use App\Eur;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\IpAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OperationsModelsTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('moneyAmounts')]
    public function test_eur_values_are_parsed_without_rounding_or_float_arithmetic(string $input, int $expected): void
    {
        $this->assertSame($expected, Eur::parse($input));
        $this->assertSame($expected, Eur::parse(Eur::decimal($expected)));
    }

    public static function moneyAmounts(): array
    {
        return [['0', 0], ['0,01', 1], ['1234.56', 123456], ['99999999,99', 9999999999]];
    }

    #[DataProvider('invalidMoney')]
    public function test_invalid_money_is_rejected_instead_of_silently_rounded(mixed $amount): void
    {
        $this->expectException(ValidationException::class);
        Eur::parse($amount);
    }

    public static function invalidMoney(): array
    {
        return [['-1'], ['1.001'], ['1e3'], ['1.234,56'], ['100000000.00'], [[]]];
    }

    #[DataProvider('contractPlans')]
    public function test_contract_year_plan_counts_only_full_intervals_in_the_recorded_term(array $attributes, int $year, int $expected): void
    {
        $contract = Contract::factory()->create($attributes);
        $this->assertSame($expected, $contract->plannedCostForYear($year));
        $this->assertDatabaseCount('budget_expenses', 0);
    }

    public static function contractPlans(): array
    {
        return [
            'monthly full year' => [['starts_on' => '2026-01-01', 'amount_cents' => 2999], 2026, 35988],
            'monthly partial year' => [['starts_on' => '2026-07-31', 'amount_cents' => 2999], 2026, 17994],
            'anchor does not drift' => [['starts_on' => '2026-01-31', 'ends_on' => '2026-03-30', 'amount_cents' => 1], 2026, 2],
            'end is inclusive' => [['starts_on' => '2026-01-31', 'ends_on' => '2026-03-31', 'amount_cents' => 1], 2026, 3],
            'quarterly' => [['starts_on' => '2026-02-01', 'billing_interval' => 'quarterly', 'amount_cents' => 10000], 2026, 40000],
            'yearly outside selected year' => [['starts_on' => '2027-01-01', 'billing_interval' => 'yearly'], 2026, 0],
            'one time' => [['starts_on' => '2026-07-01', 'billing_interval' => 'once', 'amount_cents' => 12345], 2026, 12345],
            'one time next year' => [['starts_on' => '2025-07-01', 'billing_interval' => 'once', 'amount_cents' => 12345], 2026, 0],
            'draft' => [['status' => 'draft'], 2026, 0],
            'no automatic renewal' => [['starts_on' => '2026-01-01', 'ends_on' => '2026-06-01', 'renewal_months' => 12, 'amount_cents' => 100], 2026, 600],
        ];
    }

    public function test_notice_date_handles_month_end_and_unlimited_contracts(): void
    {
        $fixed = Contract::factory()->create(['ends_on' => '2026-03-31', 'notice_months' => 1]);
        $open = Contract::factory()->create();
        $this->assertSame('2026-02-28', $fixed->notice_due_on);
        $this->assertDatabaseHas('contracts', ['id' => $fixed->id, 'notice_due_on' => '2026-02-28']);
        $this->assertNull($open->notice_due_on);
    }

    public function test_plan_actual_and_remaining_include_each_expense_once_and_no_contract_forecast(): void
    {
        $budget = Budget::factory()->create(['year' => 2026]);
        $contract = Contract::factory()->create(['amount_cents' => 10000]);
        $line = BudgetLine::factory()->for($budget)->for($contract)->create(['planned_cents' => 50000]);
        BudgetLine::factory()->for($budget)->create(['planned_cents' => 10000]);
        BudgetExpense::factory()->for($line, 'line')->create(['amount_cents' => 20000]);
        BudgetExpense::factory()->for($line, 'line')->create(['amount_cents' => 45001]);
        $this->assertSame(60000, $budget->plannedCents());
        $this->assertSame(65001, $budget->actualCents());
        $this->assertSame(-5001, $budget->remainingCents());
        $this->assertSame('−€50.01', Eur::format($budget->remainingCents()));
    }

    public function test_expense_outside_the_budget_year_is_refused_without_persisting(): void
    {
        $line = BudgetLine::factory()->for(Budget::factory()->state(['year' => 2026]))->create();
        try {
            BudgetExpense::factory()->for($line, 'line')->create(['spent_on' => '2027-01-01']);
            $this->fail('Wrong year accepted');
        } catch (ValidationException $e) {
            $this->assertSame('The expense date must be within the budget\'s financial year.', $e->errors()['spent_on'][0]);
        }
        $this->assertDatabaseCount('budget_expenses', 0);
    }

    public function test_a_contract_cannot_be_counted_in_two_positions_of_the_same_budget(): void
    {
        $budget = Budget::factory()->create(['year' => 2026]);
        $contract = Contract::factory()->create();
        BudgetLine::factory()->for($budget)->for($contract)->create();
        try {
            BudgetLine::factory()->for($budget)->for($contract)->create();
            $this->fail('Duplicate contract accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('contract_id', $e->errors());
        }
        $this->assertDatabaseCount('budget_lines', 1);
    }

    #[DataProvider('protectedParents')]
    public function test_records_with_dependencies_cannot_be_deleted(string $kind): void
    {
        $budget = Budget::factory()->create(['year' => 2026]);
        $asset = Asset::factory()->create();
        $contract = Contract::factory()->for($asset)->create();
        $line = BudgetLine::factory()->for($budget)->for($contract)->create();
        BudgetExpense::factory()->for($line, 'line')->create();
        $parent = match ($kind) {
            'budget' => $budget,'line' => $line,'asset' => $asset,'contract' => $contract
        };
        try {
            $parent->delete();
            $this->fail('Dependent data deleted');
        } catch (ValidationException) {
            $this->assertModelExists($parent);
        }
        $this->assertDatabaseCount('budget_expenses', 1);
    }

    public static function protectedParents(): array
    {
        return [['budget'], ['line'], ['asset'], ['contract']];
    }

    public function test_budget_year_and_position_cannot_be_moved_under_existing_expenses(): void
    {
        $budget = Budget::factory()->create(['year' => 2026]);
        $other = Budget::factory()->create(['year' => 2027]);
        $line = BudgetLine::factory()->for($budget)->create();
        BudgetExpense::factory()->for($line, 'line')->create();
        try {
            $budget->update(['year' => 2028]);
            $this->fail('Year moved');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('year', $e->errors());
        }
        try {
            $line->update(['budget_id' => $other->id]);
            $this->fail('Position moved');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('budget_id', $e->errors());
        }
        $this->assertDatabaseHas('budgets', ['id' => $budget->id, 'year' => 2026]);
        $this->assertDatabaseHas('budget_lines', ['id' => $line->id, 'budget_id' => $budget->id]);
    }

    public function test_only_one_asset_can_claim_a_primary_ip(): void
    {
        $ip = IpAddress::factory()->create();
        Asset::factory()->create(['ip_address_id' => $ip->id]);
        try {
            Asset::factory()->create(['ip_address_id' => $ip->id]);
            $this->fail('IP claimed twice');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ip_address_id', $e->errors());
        }
        $this->assertDatabaseCount('assets', 1);
    }

    public function test_an_ip_linked_to_inventory_cannot_be_deleted_until_unassigned(): void
    {
        $ip = IpAddress::factory()->create();
        $asset = Asset::factory()->create(['ip_address_id' => $ip->id]);
        try {
            $ip->delete();
            $this->fail('Assigned IP deleted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('address', $exception->errors());
        }
        $this->assertModelExists($ip);
        $this->assertSame($ip->id, $asset->fresh()->ip_address_id);
        $asset->update(['ip_address_id' => null]);
        $ip->delete();
        $this->assertModelMissing($ip);
    }

    #[DataProvider('invalidContractData')]
    public function test_invalid_contract_lifecycle_is_refused(array $data, string $field): void
    {
        try {
            Contract::factory()->create($data);
            $this->fail('Invalid contract accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
        $this->assertDatabaseCount('contracts', 0);
    }

    public static function invalidContractData(): array
    {
        return [[['starts_on' => '2026-06-01', 'ends_on' => '2026-01-01'], 'ends_on'], [['notice_months' => 61], 'notice_months'], [['renewal_months' => 12, 'ends_on' => null], 'renewal_months'], [['status' => 'cancelled', 'ends_on' => null], 'ends_on'], [['type' => 'invalid'], 'type'], [['starts_on' => '2026-06-01', 'minimum_term_ends_on' => '2026-05-31'], 'minimum_term_ends_on'], [['starts_on' => '2026-01-01', 'minimum_term_ends_on' => '2027-01-01', 'ends_on' => '2026-12-31'], 'minimum_term_ends_on']];
    }
}
