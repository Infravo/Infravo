<?php

namespace App\Filament\Resources\BudgetLines\Pages;

use App\Filament\ContractBillingActions;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Models\BudgetExpense;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class EditBudgetLine extends EditRecord
{
    use HasPageHeader;

    protected static string $resource = BudgetLineResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        $contract = $this->record->contract;
        if ($contract?->automatic_expenses && Gate::allows('update', $contract) && Gate::allows('create', BudgetExpense::class)) {
            ContractBillingActions::synchronize($contract);
        }
    }
}
