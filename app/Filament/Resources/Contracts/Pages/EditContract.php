<?php

namespace App\Filament\Resources\Contracts\Pages;

use App\Filament\ContractBillingActions;
use App\Filament\Resources\Contracts\ContractResource;
use App\Models\BudgetExpense;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class EditContract extends EditRecord
{
    use HasPageHeader;

    protected static string $resource = ContractResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        if (($this->record->automatic_expenses || $this->record->charges()->exists()) && Gate::allows('create', BudgetExpense::class)) {
            ContractBillingActions::synchronize($this->record);
        }
    }
}
