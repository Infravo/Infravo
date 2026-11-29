<?php

namespace App\Filament\Resources\BudgetExpenses\Pages;

use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class EditBudgetExpense extends EditRecord
{
    use HasPageHeader;

    protected static string $resource = BudgetExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
