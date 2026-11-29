<?php

namespace App\Filament\Widgets;

use App\DashboardMetrics;
use App\DomainAccess;
use App\Filament\Resources\Budgets\BudgetResource;
use App\Models\BudgetExpense;

class BudgetPlanActual extends OperationsChart
{
    protected string $view = 'filament.widgets.budget-plan-actual';

    protected static ?int $sort = 6;

    public static function canView(): bool
    {
        return DomainAccess::canRead(BudgetExpense::class);
    }

    public function getColumnSpan(): int|string|array
    {
        return ['default' => 12, 'xl' => 4];
    }

    protected function getViewData(): array
    {
        $budget = app(DashboardMetrics::class)->budget();

        return ['budget' => $budget, 'url' => $budget ? BudgetResource::getUrl('view', ['record' => $budget['id']]) : BudgetResource::getUrl()];
    }
}
