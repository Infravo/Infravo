<?php

namespace App\Filament\Pages;

use App\Filament\Widgets;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\Component;

class Dashboard extends BaseDashboard
{
    public function getColumns(): array
    {
        return ['default' => 12];
    }

    public function getWidgets(): array
    {
        return [
            Widgets\InventoryOverview::class,
            Widgets\TicketOverview::class,
            Widgets\BudgetOverview::class,
            Widgets\ContractOverview::class,
            Widgets\BudgetSpending::class,
            Widgets\BudgetPlanActual::class,
            Widgets\InventoryStatus::class,
            Widgets\OperationsWorkload::class,
            Widgets\ContractDeadlines::class,
            Widgets\SoftwareVulnerabilities::class,
            Widgets\IntuneComplianceOverview::class,
        ];
    }

    public function getWidgetsContentComponent(): Component
    {
        return parent::getWidgetsContentComponent()->extraAttributes(['class' => 'infravo-dashboard']);
    }

    public function getSubheading(): ?string
    {
        return $this->filterVisibleWidgets($this->getWidgets()) === []
            ? __('No areas have been enabled for this account yet. Please ask for the required read permissions.')
            : __('Current overview of the enabled areas.');
    }
}
