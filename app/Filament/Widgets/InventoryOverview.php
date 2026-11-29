<?php

namespace App\Filament\Widgets;

use App\DashboardMetrics;
use App\DomainAccess;
use App\Filament\Resources\Assets\AssetResource;
use App\Models\Asset;
use LaBoiteACode\FilamentDashboardWidgets\Data\Metric;

class InventoryOverview extends OperationsMetric
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return DomainAccess::canRead(Asset::class);
    }

    protected function getMetric(): Metric
    {
        abort_unless(static::canView(), 403);
        $inventory = app(DashboardMetrics::class)->inventory();
        $total = $inventory['total'];
        $active = $inventory['inUse'];
        $expired = $inventory['expired'];

        return Metric::make(__('Inventory devices'), $total)->icon('heroicon-o-computer-desktop')
            ->color($expired > 0 ? 'warning' : 'primary')
            ->description(__(':active in use · :expired with expired support', ['active' => $active, 'expired' => $expired]))->url(AssetResource::getUrl());
    }
}
