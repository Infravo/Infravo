<?php

namespace App\Filament\Widgets;

use App\DomainAccess;
use App\Filament\Resources\Contracts\ContractResource;
use App\LocalDate;
use App\Models\Contract;
use LaBoiteACode\FilamentDashboardWidgets\Data\Metric;

class ContractOverview extends OperationsMetric
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 4;

    public static function canView(): bool
    {
        return DomainAccess::canRead(Contract::class);
    }

    protected function getMetric(): Metric
    {
        abort_unless(static::canView(), 403);
        $soon = Contract::query()->where('status', 'active')->whereBetween('notice_due_on', [LocalDate::today()->toDateString(), LocalDate::today()->addDays(90)->toDateString()])->count();
        $overdue = Contract::query()->where('status', 'active')->where('notice_due_on', '<', LocalDate::today()->toDateString())->count();

        return Metric::make(__('Contract deadlines'), $soon + $overdue)->icon('heroicon-o-calendar-days')
            ->color($overdue > 0 ? 'danger' : ($soon > 0 ? 'warning' : 'primary'))
            ->description(__(':soon in the next 90 days · :overdue overdue', ['soon' => $soon, 'overdue' => $overdue]))->url(ContractResource::getUrl());
    }
}
