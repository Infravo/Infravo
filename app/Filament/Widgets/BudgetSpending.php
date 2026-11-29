<?php

namespace App\Filament\Widgets;

use App\DashboardMetrics;
use App\DomainAccess;
use App\Filament\Resources\Budgets\BudgetResource;
use App\Models\BudgetExpense;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Attributes\Computed;

class BudgetSpending extends OperationsChart implements HasSchemas
{
    use InteractsWithSchemas;

    protected string $view = 'filament.widgets.budget-spending';

    protected static ?int $sort = 5;

    public static function canView(): bool
    {
        return DomainAccess::canRead(BudgetExpense::class);
    }

    public function getColumnSpan(): int|string|array
    {
        return ['default' => 12, 'xl' => 8];
    }

    public function chartTabs(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make(__('Spending view'))->key('spending-modes')
                ->extraAttributes(['class' => 'ops-chart-tabs'])->tabs([
                    Tab::make(__('Cumulative'))->key('cumulative', isInheritable: false)->schema([
                        View::make('filament.widgets.spending-chart-panel')->viewData(fn (): array => [...$this->spendingData, 'chartMode' => 'cumulative']),
                    ]),
                    Tab::make(__('Monthly'))->key('monthly', isInheritable: false)->schema([
                        View::make('filament.widgets.spending-chart-panel')->viewData(fn (): array => [...$this->spendingData, 'chartMode' => 'monthly']),
                    ]),
                ]),
        ]);
    }

    protected function getViewData(): array
    {
        return $this->spendingData;
    }

    #[Computed]
    public function spendingData(): array
    {
        $budget = app(DashboardMetrics::class)->budget();

        return ['budget' => $budget, 'url' => $budget ? BudgetResource::getUrl('view', ['record' => $budget['id']]) : BudgetResource::getUrl(),
            'chart' => $budget ? ['type' => 'spending', 'months' => $budget['months'], 'monthly' => $budget['monthly'], 'cumulative' => $budget['cumulative']] : null];
    }
}
