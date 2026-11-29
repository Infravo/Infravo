<?php

namespace App\Filament\Widgets;

use App\DashboardMetrics;
use App\DomainAccess;
use App\Models\Task;
use App\ProcurementAccess;
use App\SupportAccess;

class OperationsWorkload extends OperationsChart
{
    protected string $view = 'filament.widgets.operations-workload';

    protected static ?int $sort = 8;

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user !== null && (SupportAccess::canReadAll($user) || DomainAccess::canRead(Task::class) || ProcurementAccess::canReadAll($user));
    }

    protected function getViewData(): array
    {
        return ['sections' => app(DashboardMetrics::class)->workload()];
    }
}
