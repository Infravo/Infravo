<?php

namespace App\Filament\Widgets;

use LaBoiteACode\FilamentDashboardWidgets\Widgets\MetricWidget;

abstract class OperationsMetric extends MetricWidget
{
    protected string $view = 'filament.widgets.operations-metric';

    protected static bool $isLazy = false;

    public function getColumnSpan(): int|string|array
    {
        $count = count(array_filter([InventoryOverview::class, TicketOverview::class, BudgetOverview::class, ContractOverview::class], fn (string $widget): bool => $widget::canView()));

        return ['default' => 12, 'md' => $count === 1 ? 12 : 6, 'xl' => (int) (12 / max(1, $count))];
    }
}
