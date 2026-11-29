<?php

namespace App\Filament\Resources\Budgets\Pages;

use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Filament\Resources\Budgets\BudgetResource;
use App\Models\BudgetLine;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ViewBudget extends ViewRecord
{
    use HasPageHeader;

    protected static string $resource = BudgetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm'),
            Action::make('addChild')->label(__('Add budget line'))->color('gray')->outlined()->size('sm')
                ->visible(fn () => Gate::allows('create', BudgetLine::class))
                ->url(fn () => BudgetLineResource::getUrl('create', ['budget_id' => $this->getRecord()->id])),
            OperationsHistoryAction::make(),
        ];
    }
}
