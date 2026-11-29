<?php

namespace App\Filament\Widgets;

use App\DomainAccess;
use App\Eur;
use App\Filament\Resources\Budgets\BudgetResource;
use App\LocalDate;
use App\Models\Budget;
use App\Models\BudgetExpense;
use LaBoiteACode\FilamentDashboardWidgets\Data\Metric;

class BudgetOverview extends OperationsMetric
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 3;

    public static function canView(): bool
    {
        return DomainAccess::canRead(BudgetExpense::class);
    }

    protected function getMetric(): Metric
    {
        abort_unless(static::canView(), 403);
        $budget = Budget::query()->withFigures()->where('year', LocalDate::year())->first();
        if ($budget === null) {
            return Metric::make(__('Remaining budget :year', ['year' => LocalDate::year()]), '—')->description(__('No annual budget yet.'))->icon('heroicon-o-banknotes')->color('gray')->url(BudgetResource::getUrl());
        }
        $plan = $budget->plannedCents();
        $actual = $budget->actualCents();
        $remaining = $plan - $actual;

        return Metric::make(__('Remaining budget :year', ['year' => LocalDate::year()]), Eur::format($remaining))->icon('heroicon-o-banknotes')
            ->description(__($remaining < 0 ? 'Budget exceeded · Plan :plan · Actual :actual' : 'Plan :plan · Actual :actual', ['plan' => Eur::format($plan), 'actual' => Eur::format($actual)]))
            ->color($remaining < 0 ? 'danger' : 'primary')->url(BudgetResource::getUrl('view', ['record' => $budget]));
    }
}
