<?php

namespace App;

use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\ProcurementRequest;
use App\Models\SupportTicket;
use App\Models\Task;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class DashboardMetrics
{
    /** @return array{total:int, inUse:int, expired:int, slices:array<int, array{name:string, value:int, color:string}>} */
    public function inventory(): array
    {
        abort_unless(DomainAccess::canRead(Asset::class), 403);
        $rows = Asset::query()->selectRaw('status, COUNT(*) AS total, SUM(CASE WHEN status != ? AND support_until < ? THEN 1 ELSE 0 END) AS expired', ['retired', LocalDate::today()->toDateString()])
            ->groupBy('status')->toBase()->get()->keyBy('status');
        $colors = ['in_stock' => 'cyan', 'in_use' => 'blue', 'out_of_sync' => 'rose', 'repair' => 'amber', 'retired' => 'slate'];
        $slices = [];
        foreach (Asset::STATUSES as $status => $label) {
            $slices[] = ['name' => $label, 'value' => (int) ($rows[$status]->total ?? 0), 'color' => $colors[$status]];
        }

        return ['total' => (int) $rows->sum('total'), 'inUse' => (int) ($rows['in_use']->total ?? 0),
            'expired' => (int) $rows->sum('expired'), 'slices' => $slices];
    }

    /** @return array{total:int, open:int, urgent:int, counts:array<string,int>} */
    public function tickets(): array
    {
        abort_unless(auth()->user() !== null && SupportAccess::canReadAll(auth()->user()), 403);
        $rows = SupportTicket::query()->selectRaw("status, COUNT(*) AS total, SUM(CASE WHEN priority IN ('high', 'urgent') THEN 1 ELSE 0 END) AS urgent")
            ->groupBy('status')->toBase()->get()->keyBy('status');
        $counts = [];
        foreach (SupportTicket::STATUSES as $status => $label) {
            $counts[$status] = (int) ($rows[$status]->total ?? 0);
        }

        return ['total' => array_sum($counts), 'open' => $counts['new'] + $counts['in_progress'] + $counts['waiting'],
            'urgent' => (int) collect(['new', 'in_progress', 'waiting'])->sum(fn (string $status): int => (int) ($rows[$status]->urgent ?? 0)),
            'counts' => $counts];
    }

    /**
     * @return array{
     *     id:int, name:string, year:int, plan:int, actual:int, remaining:int, expected:int, forecast:int, utilization:float|null,
     *     categories:array<int,array{label:string,plan:int,actual:int,percentage:float|null,color:string}>,
     *     months:array<int,string>, monthly:array<int,int|null>, cumulative:array<int,int|null>,
     *     recordCount:int, bookedToDate:int, futureAmount:int
     * }|null
     */
    public function budget(): ?array
    {
        abort_unless(DomainAccess::canRead(BudgetExpense::class), 403);
        $budget = Budget::query()->withFigures()->where('year', LocalDate::year())->first();
        if ($budget === null) {
            return null;
        }
        $plans = BudgetLine::where('budget_id', $budget->id)->selectRaw('category, SUM(planned_cents) AS total')->groupBy('category')->pluck('total', 'category');
        $expenses = BudgetExpense::query()->confirmed()->whereHas('line', fn (Builder $lines): Builder => $lines->where('budget_id', $budget->id))
            ->whereBetween('spent_on', [$budget->year.'-01-01', $budget->year.'-12-31']);
        $months = (clone $expenses)->selectRaw("SUBSTR(spent_on, 1, 7) AS month, SUM(CASE WHEN kind = 'credit' THEN -amount_cents ELSE amount_cents END) AS total, SUM(CASE WHEN spent_on <= ? THEN CASE WHEN kind = 'credit' THEN -amount_cents ELSE amount_cents END ELSE 0 END) AS until_today, COUNT(*) AS records", [LocalDate::today()->toDateString()])
            ->groupByRaw('SUBSTR(spent_on, 1, 7)')->toBase()->get()->keyBy('month');
        $actuals = (clone $expenses)->join('budget_lines', 'budget_lines.id', '=', 'budget_expenses.budget_line_id')
            ->selectRaw("budget_lines.category, SUM(CASE WHEN budget_expenses.kind = 'credit' THEN -budget_expenses.amount_cents ELSE budget_expenses.amount_cents END) AS total")->groupBy('budget_lines.category')->pluck('total', 'category');
        $plan = (int) $plans->sum();
        $actual = (int) $months->sum('total');
        $toDate = (int) $months->sum('until_today');
        $colors = ['hardware' => 'blue', 'software' => 'violet', 'telecom' => 'cyan', 'infrastructure' => 'amber', 'services' => 'green', 'other' => 'slate'];
        $categories = [];
        foreach (BudgetLine::CATEGORIES as $category => $label) {
            $categoryPlan = (int) ($plans[$category] ?? 0);
            $categoryActual = (int) ($actuals[$category] ?? 0);
            if ($categoryPlan !== 0 || $categoryActual !== 0) {
                $categories[] = ['label' => $label, 'plan' => $categoryPlan, 'actual' => $categoryActual,
                    'percentage' => $categoryPlan > 0 ? $categoryActual / $categoryPlan * 100 : null, 'color' => $colors[$category]];
            }
        }
        $labels = [];
        $monthly = [];
        $cumulative = [];
        $running = 0;
        for ($month = 1; $month <= 12; $month++) {
            $date = CarbonImmutable::create($budget->year, $month, 1);
            $labels[] = $date->locale(Locales::current())->translatedFormat('M');
            $value = (int) ($months[$date->format('Y-m')]->until_today ?? 0);
            $running += $value;
            $monthly[] = $month <= LocalDate::today()->month ? $value : null;
            $cumulative[] = $month <= LocalDate::today()->month ? $running : null;
        }

        return ['id' => $budget->id, 'name' => $budget->name, 'year' => $budget->year,
            'plan' => $plan, 'actual' => $actual, 'remaining' => $plan - $actual,
            'utilization' => $plan > 0 ? $actual / $plan * 100 : null, 'categories' => $categories,
            'months' => $labels, 'monthly' => $monthly, 'cumulative' => $cumulative,
            'recordCount' => (int) $months->sum('records'), 'bookedToDate' => $toDate, 'futureAmount' => $actual - $toDate,
            'expected' => $budget->expectedCents(), 'forecast' => $budget->forecastCents()];
    }

    /** @return array<int, array{label:string,url:string,total:int,headline:string,detail:string,segments:array<int,array{label:string,value:int,color:string}>}> */
    public function workload(): array
    {
        $user = auth()->user();
        abort_unless($user !== null && (SupportAccess::canReadAll($user) || DomainAccess::canRead(Task::class) || ProcurementAccess::canReadAll($user)), 403);
        $sections = [];
        if (SupportAccess::canReadAll($user)) {
            $tickets = $this->tickets();
            $sections[] = ['label' => __('Tickets'), 'url' => SupportTicketResource::getUrl(), 'total' => $tickets['open'],
                'headline' => __(':count open', ['count' => $tickets['open']]), 'detail' => __(':count with high or urgent priority', ['count' => $tickets['urgent']]),
                'segments' => [
                    ['label' => __('New'), 'value' => $tickets['counts']['new'], 'color' => 'blue'],
                    ['label' => __('In progress'), 'value' => $tickets['counts']['in_progress'], 'color' => 'cyan'],
                    ['label' => __('Waiting'), 'value' => $tickets['counts']['waiting'], 'color' => 'amber'],
                ]];
        }
        if (DomainAccess::canRead(Task::class)) {
            $rows = Task::query()->selectRaw("status, COUNT(*) AS total, SUM(CASE WHEN due_on < ? AND status != 'done' THEN 1 ELSE 0 END) AS overdue", [LocalDate::today()->toDateString()])
                ->groupBy('status')->toBase()->get()->keyBy('status');
            $segments = [];
            $colors = ['todo' => 'blue', 'in_progress' => 'cyan', 'blocked' => 'rose'];
            foreach ($colors as $status => $color) {
                $segments[] = ['label' => __(Task::STATUSES[$status]), 'value' => (int) ($rows[$status]->total ?? 0), 'color' => $color];
            }
            $total = array_sum(array_column($segments, 'value'));
            $sections[] = ['label' => __('Tasks'), 'url' => TaskResource::getUrl(), 'total' => $total,
                'headline' => __(':count open', ['count' => $total]), 'detail' => __(':overdue overdue · :done done', ['overdue' => (int) $rows->sum('overdue'), 'done' => (int) ($rows['done']->total ?? 0)]),
                'segments' => $segments];
        }
        if (ProcurementAccess::canReadAll($user)) {
            $stages = [
                'In review' => ['submitted', 'in_review', 'changes_requested', 'pending_approval'],
                'Released' => ['approved', 'sap_error'],
                'In fulfilment' => ['sent_to_sap', 'ordered', 'partially_received', 'received'],
            ];
            $rows = ProcurementRequest::query()->whereIn('status', array_merge(...array_values($stages)))
                ->selectRaw('status, COUNT(*) AS total, SUM(total_cents) AS volume')->groupBy('status')->toBase()->get()->keyBy('status');
            $segments = [];
            foreach ($stages as $label => $statuses) {
                $segments[] = ['label' => __($label), 'value' => array_sum(array_map(fn (string $status): int => (int) ($rows[$status]->total ?? 0), $statuses)),
                    'color' => ['In review' => 'violet', 'Released' => 'blue', 'In fulfilment' => 'cyan'][$label]];
            }
            $total = (int) $rows->sum('total');
            $sections[] = ['label' => __('Procurement'), 'url' => ProcurementRequestResource::getUrl(), 'total' => $total,
                'headline' => __(':count active requests', ['count' => $total]), 'detail' => __(':amount net request volume', ['amount' => Eur::format((int) $rows->sum('volume'))]),
                'segments' => $segments];
        }

        return $sections;
    }
}
