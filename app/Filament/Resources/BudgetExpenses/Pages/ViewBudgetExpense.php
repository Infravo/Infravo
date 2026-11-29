<?php

namespace App\Filament\Resources\BudgetExpenses\Pages;

use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ViewBudgetExpense extends ViewRecord
{
    use HasPageHeader;

    protected static string $resource = BudgetExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm'),
            ...OperationsAttachmentActions::forRecord(),
            OperationsHistoryAction::make(),
        ];
    }
}
