<?php

namespace App\Filament\Resources\BudgetLines\Pages;

use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Models\BudgetExpense;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ViewBudgetLine extends ViewRecord
{
    use HasPageHeader;

    protected static string $resource = BudgetLineResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm'),
            Action::make('addChild')->label(__('Record actual expense'))->color('gray')->outlined()->size('sm')
                ->visible(fn () => Gate::allows('create', BudgetExpense::class))
                ->url(fn () => BudgetExpenseResource::getUrl('create', ['budget_line_id' => $this->getRecord()->id])),
            OperationsHistoryAction::make(),
        ];
    }
}
