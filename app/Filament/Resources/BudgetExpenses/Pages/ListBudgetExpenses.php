<?php

namespace App\Filament\Resources\BudgetExpenses\Pages;

use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ListBudgetExpenses extends ListRecords
{
    use HasPageHeader;

    protected static string $resource = BudgetExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
