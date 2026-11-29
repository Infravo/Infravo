<?php

namespace App\Filament\Resources\BudgetLines\Pages;

use App\Filament\ContractBillingActions;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Models\BudgetExpense;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class CreateBudgetLine extends CreateRecord
{
    use HasPageHeader;

    protected static string $resource = BudgetLineResource::class;

    protected function afterCreate(): void
    {
        $contract = $this->record->contract;
        if ($contract?->automatic_expenses && Gate::allows('update', $contract) && Gate::allows('create', BudgetExpense::class)) {
            ContractBillingActions::synchronize($contract);
        }
    }
}
