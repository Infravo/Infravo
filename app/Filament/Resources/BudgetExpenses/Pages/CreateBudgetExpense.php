<?php

namespace App\Filament\Resources\BudgetExpenses\Pages;

use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use Filament\Resources\Pages\CreateRecord;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class CreateBudgetExpense extends CreateRecord
{
    use HasPageHeader;

    protected static string $resource = BudgetExpenseResource::class;
}
