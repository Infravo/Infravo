<?php

namespace App\Filament\Widgets;

use LaBoiteACode\FilamentDashboardWidgets\Widgets\DashboardWidget;

abstract class OperationsChart extends DashboardWidget
{
    protected static bool $isLazy = false;

    public function updateChartData(): void
    {
        abort_unless(static::canView(), 403);
    }

    public static function secondaryColumnSpan(): array
    {
        $count = count(array_filter([InventoryStatus::class, OperationsWorkload::class, ContractDeadlines::class], fn (string $widget): bool => $widget::canView()));

        return ['default' => 12, 'md' => $count === 1 ? 12 : 6, 'xl' => (int) (12 / max(1, $count))];
    }

    public function getColumnSpan(): int|string|array
    {
        return static::secondaryColumnSpan();
    }
}
