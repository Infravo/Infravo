<?php

namespace App\Filament\Resources\Contracts\Pages;

use App\Filament\ContractBillingActions;
use App\Filament\Resources\Contracts\ContractResource;
use App\Models\BudgetExpense;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class CreateContract extends CreateRecord
{
    use HasPageHeader;

    protected static string $resource = ContractResource::class;

    protected function afterCreate(): void
    {
        if ($this->record->automatic_expenses && Gate::allows('create', BudgetExpense::class)) {
            ContractBillingActions::synchronize($this->record);
        }
    }
}
