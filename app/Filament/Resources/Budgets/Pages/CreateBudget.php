<?php

namespace App\Filament\Resources\Budgets\Pages;

use App\Filament\Resources\Budgets\BudgetResource;
use Filament\Resources\Pages\CreateRecord;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class CreateBudget extends CreateRecord
{
    use HasPageHeader;

    protected static string $resource = BudgetResource::class;
}
