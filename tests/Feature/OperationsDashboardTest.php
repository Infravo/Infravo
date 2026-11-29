<?php

namespace Tests\Feature;

use App\DomainAccess;
use App\Filament\Resources\Budgets\BudgetResource;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Widgets\BudgetOverview;
use App\Filament\Widgets\BudgetPlanActual;
use App\Filament\Widgets\BudgetSpending;
use App\Filament\Widgets\ContractDeadlines;
use App\Filament\Widgets\ContractOverview;
use App\Filament\Widgets\InventoryOverview;
use App\Filament\Widgets\InventoryStatus;
use App\Filament\Widgets\OperationsWorkload;
use App\Filament\Widgets\TicketOverview;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OperationsDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_reader_sees_only_inventory_data_and_revocation_blocks_refresh(): void
    {
        Asset::factory()->create(['status' => 'in_use']);
        Contract::factory()->create();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Asset', 'View:Asset'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $this->get('/infravo')->assertOk()->assertSee('1 in use')->assertDontSee('Contract deadlines')->assertDontSee('Remaining budget');
        $widget = Livewire::test(InventoryOverview::class)->assertSee('1 in use');
        $user->revokePermissionTo('View:Asset');
        $widget->call('$refresh')->assertForbidden();
    }

    public function test_dashboard_uses_actual_budget_totals_and_recorded_contract_deadlines(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        $budget = Budget::factory()->create(['year' => 2026]);
        $line = BudgetLine::factory()->for($budget)->create(['planned_cents' => 10000]);
        BudgetExpense::factory()->for($line, 'line')->create(['amount_cents' => 2501]);
        Contract::factory()->create(['ends_on' => '2026-08-01', 'notice_months' => 1]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Livewire::test(BudgetOverview::class)->assertSee('€74.99')->assertSee('€100.00')->assertSee('€25.01');
        Livewire::test(ContractOverview::class)->assertSee('Contract deadlines')->assertSee('1 in the next 90 days');
    }

    #[DataProvider('businessWidgets')]
    public function test_direct_widget_request_cannot_bypass_missing_domain_permissions(string $widget, string $permission, string $refresh): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Livewire::test($widget)->assertForbidden();
    }

    public function test_inventory_chart_counts_each_status_and_refreshes_changed_data(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        Asset::factory()->count(5)->sequence(
            ['status' => 'in_stock'], ['status' => 'in_use'], ['status' => 'in_use'],
            ['status' => 'repair'], ['status' => 'retired'],
        )->create();
        $this->signInReader([Asset::class]);

        $widget = Livewire::test(InventoryStatus::class);

        $widget->assertOk()->assertSee('Total: 5 devices')->assertSee('In use · 2')
            ->assertSee('In stock · 1')->assertSee('In repair · 1')->assertSee('Retired · 1');
        Asset::factory()->create(['status' => 'repair']);
        $widget->call('updateChartData')->assertOk()->assertSee('Total: 6 devices')->assertSee('In repair · 2');
    }

    public function test_deadlines_include_overdue_today_and_day_ninety_but_exclude_inactive_and_later_contracts(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        $overdue = Contract::factory()->create(['name' => 'Frist Mai', 'ends_on' => '2026-05-31', 'notice_months' => 0]);
        Contract::factory()->create(['name' => 'Frist heute', 'ends_on' => '2026-06-01', 'notice_months' => 0]);
        Contract::factory()->create(['name' => 'Frist Tag 90', 'ends_on' => '2026-08-30', 'notice_months' => 0]);
        Contract::factory()->create(['name' => 'Frist Tag 91', 'ends_on' => '2026-08-31', 'notice_months' => 0]);
        Contract::factory()->create(['name' => 'Bereits gekündigt', 'status' => 'cancelled', 'ends_on' => '2026-06-01', 'notice_months' => 0]);
        Contract::factory()->create(['name' => 'Ohne Laufzeitende', 'ends_on' => null]);
        $this->signInReader([Contract::class]);

        Livewire::test(ContractDeadlines::class)->assertOk()
            ->assertSeeInOrder(['Frist Mai', 'Past due', 'Frist heute', 'Due today', 'Frist Tag 90'])
            ->assertSee('Cancel by 31 May 2026')->assertSee('Cancel by 30 Aug 2026')
            ->assertSee(ContractResource::getUrl('view', ['record' => $overdue]))->assertSee('All contracts')
            ->assertDontSee('Frist Tag 91')->assertDontSee('Bereits gekündigt')->assertDontSee('Ohne Laufzeitende');
        Livewire::test(ContractOverview::class)->assertOk()->assertSee('2 in the next 90 days · 1 overdue');
    }

    public function test_deadlines_show_the_earliest_five_instead_of_the_most_recently_created_contracts(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        foreach ([6, 5, 4, 3, 2, 1] as $day) {
            Contract::factory()->create(['name' => 'Vertrag '.$day, 'ends_on' => '2026-06-0'.$day, 'notice_months' => 0]);
        }
        $this->signInReader([Contract::class]);

        Livewire::test(ContractDeadlines::class)->assertOk()
            ->assertSeeInOrder(['Vertrag 1', 'Vertrag 2', 'Vertrag 3', 'Vertrag 4', 'Vertrag 5'])
            ->assertDontSee('Vertrag 6');
    }

    public function test_budget_details_sum_only_current_year_plan_positions_and_actual_expenses_once(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        Asset::factory()->create(['purchase_cost_cents' => 99000]);
        $contract = Contract::factory()->create(['amount_cents' => 89000]);
        $budget = Budget::factory()->create(['year' => 2026, 'name' => 'Aktuelles <script>IT-Budget</script>']);
        $line = BudgetLine::factory()->for($budget)->for($contract)->create(['planned_cents' => 10000]);
        BudgetLine::factory()->for($budget)->create(['planned_cents' => 5000]);
        BudgetExpense::factory()->for($line, 'line')->create(['amount_cents' => 2501]);
        BudgetExpense::factory()->for($line, 'line')->create(['amount_cents' => 1000]);
        $otherLine = BudgetLine::factory()->for(Budget::factory()->state(['year' => 2025]))->create(['planned_cents' => 70000]);
        BudgetExpense::factory()->for($otherLine, 'line')->create(['amount_cents' => 55555, 'spent_on' => '2025-06-01']);
        $this->signInReader([Budget::class, BudgetLine::class, BudgetExpense::class]);

        Livewire::test(BudgetPlanActual::class)->assertOk()->assertSee('Plan / Actual 2026')
            ->assertSee('Aktuelles <script>IT-Budget</script>')->assertSee('€150.00')->assertSee('€35.01')->assertSee('€114.99')
            ->assertSee('23.3')->assertSee('Available')->assertSee(BudgetResource::getUrl('view', ['record' => $budget]))
            ->assertDontSee('555.55')->assertDontSee('990.00')->assertDontSee('890.00')
            ->assertDontSee('<script>IT-Budget</script>', false);
    }

    #[DataProvider('budgetBalances')]
    public function test_budget_shows_overspending_and_does_not_invent_utilization_without_a_plan(int $plan, int $actual, string $remaining, string $state, string $utilization): void
    {
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        $budget = Budget::factory()->create(['year' => 2026]);
        $line = BudgetLine::factory()->for($budget)->create(['planned_cents' => $plan]);
        if ($actual > 0) {
            BudgetExpense::factory()->for($line, 'line')->create(['amount_cents' => $actual]);
        }
        $this->signInReader([Budget::class, BudgetLine::class, BudgetExpense::class]);

        Livewire::test(BudgetPlanActual::class)->assertOk()->assertSee($remaining)->assertSee($state)->assertSee($utilization);
        Livewire::test(BudgetOverview::class)->assertOk()->assertSee($remaining);
    }

    public function test_empty_domains_show_honest_empty_states_and_missing_budget_is_not_a_zero_balance(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        $this->signInReader(DomainAccess::MODELS);

        Livewire::test(InventoryStatus::class)->assertOk()->assertSee('No inventory devices yet');
        Livewire::test(ContractDeadlines::class)->assertOk()->assertSee('No open notice periods');
        Livewire::test(BudgetPlanActual::class)->assertOk()->assertSee('No annual budget yet');
        Livewire::test(BudgetOverview::class)->assertOk()->assertSee('—')->assertSee('No annual budget yet.')->assertDontSee('0.00');
    }

    #[DataProvider('businessWidgets')]
    public function test_revoked_domain_read_permission_blocks_widget_refresh(string $widget, string $permission, string $refresh): void
    {
        $user = $this->signInReader(DomainAccess::MODELS);
        $component = Livewire::test($widget)->assertOk();
        $user->revokePermissionTo($permission);

        $component->call($refresh)->assertForbidden();
    }

    public function test_baseline_user_receives_an_explanation_instead_of_business_data(): void
    {
        $this->signInReader([]);

        $this->get('/infravo')->assertOk()->assertSee('No areas have been enabled for this account yet')
            ->assertDontSee('Plan / Actual')->assertDontSee('Devices by status')->assertDontSee('Notice periods');
    }

    public function test_contract_titles_and_provider_names_are_escaped_in_the_deadline_list(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        Contract::factory()->create(['name' => '<script>alert(1)</script>', 'provider' => '<img src=x onerror=alert(1)>', 'ends_on' => '2026-06-01']);
        $this->signInReader([Contract::class]);

        Livewire::test(ContractDeadlines::class)->assertOk()->assertSee('&lt;script&gt;', false)->assertSee('&lt;img', false)
            ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<img src=x onerror=alert(1)>', false);
    }

    public function test_spending_chart_uses_exact_monthly_expenses_and_leaves_future_months_unmeasured(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 15)->startOfDay());
        $budget = Budget::factory()->create(['year' => 2026]);
        $line = BudgetLine::factory()->for($budget)->create(['category' => 'hardware', 'planned_cents' => 10000]);
        BudgetLine::factory()->for($budget)->create(['category' => 'hardware', 'planned_cents' => 5000]);
        BudgetExpense::factory()->for($line, 'line')->create(['spent_on' => '2026-01-01', 'amount_cents' => 1001]);
        BudgetExpense::factory()->for($line, 'line')->create(['spent_on' => '2026-06-15', 'amount_cents' => 2002]);
        BudgetExpense::factory()->for($line, 'line')->create(['spent_on' => '2026-06-16', 'amount_cents' => 3003]);
        BudgetExpense::factory()->for($line, 'line')->create(['spent_on' => '2026-12-01', 'amount_cents' => 4004]);
        $otherLine = BudgetLine::factory()->for(Budget::factory()->state(['year' => 2025]))->create();
        BudgetExpense::factory()->for($otherLine, 'line')->create(['spent_on' => '2025-06-15', 'amount_cents' => 99999]);
        $this->signInReader([Budget::class, BudgetLine::class, BudgetExpense::class]);

        $widget = Livewire::test(BudgetSpending::class)->assertOk()->assertSee('€30.03')->assertSee('€70.07')->assertDontSee('999.99');

        $chart = $widget->viewData('chart');
        $this->assertSame([1001, 0, 0, 0, 0, 2002, null, null, null, null, null, null], $chart['monthly']);
        $this->assertSame([1001, 1001, 1001, 1001, 1001, 3003, null, null, null, null, null, null], $chart['cumulative']);
        $this->assertSame(15000, $widget->viewData('budget')['plan']);
        $this->assertSame(10010, $widget->viewData('budget')['categories'][0]['actual']);
        $widget->call('updateChartData')->assertOk();

        BudgetExpense::factory()->for($line, 'line')->create(['spent_on' => '2026-06-15', 'amount_cents' => 100]);
        $widget->call('updateChartData')->assertOk()->assertSee('€31.03');
        $this->assertSame(3103, $widget->viewData('chart')['cumulative'][5]);
    }

    public function test_ticket_metrics_count_only_open_statuses_and_require_global_ticket_access(): void
    {
        Notification::fake();
        SupportTicket::factory()->count(5)->sequence(
            ['status' => 'new', 'priority' => 'normal'], ['status' => 'in_progress', 'priority' => 'high'],
            ['status' => 'waiting', 'priority' => 'urgent'], ['status' => 'resolved', 'priority' => 'urgent'],
            ['status' => 'closed', 'priority' => 'urgent'],
        )->create();
        $user = $this->signInReader([SupportTicket::class]);
        $component = Livewire::test(TicketOverview::class)->assertOk()->assertSee('1 new · 2 with high priority');
        $workload = Livewire::test(OperationsWorkload::class)->assertOk()->assertSee('3 open')->assertDontSee('Tasks')->assertDontSee('Procurement');
        $this->assertSame(3, $workload->viewData('sections')[0]['total']);
        $user->givePermissionTo(Permission::findOrCreate('ViewOwn:SupportTicket', 'web'));
        $user->revokePermissionTo('View:SupportTicket');

        $component->call('$refresh')->assertForbidden();
        $workload->call('$refresh')->assertForbidden();
        $this->get('/infravo')->assertOk()->assertDontSee('Open tickets');
        Notification::assertNothingSent();
    }

    public function test_task_workload_counts_overdue_open_tasks_and_hides_other_domains(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 15)->startOfDay());
        Task::factory()->count(4)->sequence(
            ['status' => 'todo', 'due_on' => '2026-06-14'], ['status' => 'in_progress', 'due_on' => '2026-06-15'],
            ['status' => 'blocked', 'due_on' => null], ['status' => 'done', 'due_on' => '2026-06-01'],
        )->create();
        $user = $this->signInReader([Task::class]);

        $widget = Livewire::test(OperationsWorkload::class)->assertOk()->assertSee('3 open')->assertSee('1 overdue · 1 done')
            ->assertDontSee('Tickets')->assertDontSee('Procurement');
        $user->revokePermissionTo('View:Task');

        $widget->call('$refresh')->assertForbidden();
    }

    public function test_procurement_workload_excludes_drafts_and_terminal_requests_from_active_net_volume(): void
    {
        Notification::fake();
        Http::preventStrayRequests();
        $requests = ProcurementRequest::factory()->count(6)->create();
        foreach (['draft', 'submitted', 'ordered', 'completed', 'cancelled', 'rejected'] as $index => $status) {
            DB::table('procurement_requests')->where('id', $requests[$index]->id)->update(['status' => $status, 'total_cents' => ($index + 1) * 10001]);
        }
        $user = $this->signInReader([]);
        $user->givePermissionTo(Permission::findOrCreate('Review:ProcurementRequest', 'web'));

        $widget = Livewire::test(OperationsWorkload::class)->assertOk()->assertSee('2 active requests')->assertSee('€500.05')->assertSee('net request volume')
            ->assertDontSee('Tickets')->assertDontSee('Tasks');
        $this->assertSame([1, 0, 1], array_column($widget->viewData('sections')[0]['segments'], 'value'));
        $user->revokePermissionTo('Review:ProcurementRequest');

        $widget->call('$refresh')->assertForbidden();
        Livewire::test(OperationsWorkload::class)->assertForbidden();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    private function signInReader(array $models): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($models as $model) {
            foreach (['ViewAny', 'View'] as $action) {
                $user->givePermissionTo(Permission::findOrCreate($action.':'.class_basename($model), 'web'));
            }
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    public static function businessWidgets(): array
    {
        return [
            'inventory metric' => [InventoryOverview::class, 'View:Asset', '$refresh'],
            'inventory chart' => [InventoryStatus::class, 'View:Asset', 'updateChartData'],
            'contract metric' => [ContractOverview::class, 'View:Contract', '$refresh'],
            'deadline list' => [ContractDeadlines::class, 'View:Contract', '$refresh'],
            'budget metric' => [BudgetOverview::class, 'View:Budget', '$refresh'],
            'budget details' => [BudgetPlanActual::class, 'View:Budget', '$refresh'],
            'spending chart' => [BudgetSpending::class, 'View:Budget', 'updateChartData'],
        ];
    }

    public static function budgetBalances(): array
    {
        return [
            'unplanned without expenses' => [0, 0, '€0.00', 'Unplanned', 'No planned amount'],
            'expenses without plan' => [0, 1, '−€0.01', 'Exceeded', 'No planned amount'],
            'fully spent' => [10000, 10000, '€0.00', 'Used up', '100'],
            'overspent' => [10000, 12500, '−€25.00', 'Exceeded', '125'],
        ];
    }
}
