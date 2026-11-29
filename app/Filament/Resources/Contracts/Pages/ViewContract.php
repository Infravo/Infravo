<?php

namespace App\Filament\Resources\Contracts\Pages;

use App\Filament\ContractBillingActions;
use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\Contracts\ContractResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ViewContract extends ViewRecord
{
    use HasPageHeader;

    protected static string $resource = ContractResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm'),
            ActionGroup::make([ContractBillingActions::budget(), ContractBillingActions::rate(), ContractBillingActions::refresh()])->label(__('Billing'))->button()->color('gray'),
            ...OperationsAttachmentActions::forRecord(),
            OperationsHistoryAction::make(),
        ];
    }
}
