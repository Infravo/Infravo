<?php

namespace App\Filament\Widgets;

use App\DashboardMetrics;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\SupportAccess;
use LaBoiteACode\FilamentDashboardWidgets\Data\Metric;

class TicketOverview extends OperationsMetric
{
    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        return auth()->user() !== null && SupportAccess::canReadAll(auth()->user());
    }

    protected function getMetric(): Metric
    {
        $tickets = app(DashboardMetrics::class)->tickets();

        return Metric::make(__('Open tickets'), $tickets['open'])->icon('heroicon-o-lifebuoy')
            ->description(__(':new new · :urgent with high priority', ['new' => $tickets['counts']['new'], 'urgent' => $tickets['urgent']]))
            ->color($tickets['urgent'] > 0 ? 'warning' : 'primary')->url(SupportTicketResource::getUrl());
    }
}
