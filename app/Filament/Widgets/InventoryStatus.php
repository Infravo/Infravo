<?php

namespace App\Filament\Widgets;

use App\DashboardMetrics;
use App\DomainAccess;
use App\Filament\Resources\Assets\AssetResource;
use App\Models\Asset;

class InventoryStatus extends OperationsChart
{
    protected string $view = 'filament.widgets.inventory-status';

    protected static ?int $sort = 7;

    public static function canView(): bool
    {
        return DomainAccess::canRead(Asset::class);
    }

    protected function getViewData(): array
    {
        $inventory = app(DashboardMetrics::class)->inventory();

        return ['inventory' => $inventory, 'url' => AssetResource::getUrl(),
            'chart' => ['type' => 'inventory', 'total' => $inventory['total'], 'slices' => $inventory['slices']]];
    }
}
