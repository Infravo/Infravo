<?php

namespace App\Filament\Resources\ExternalServiceProviders\Pages;

use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\ExternalServiceProviders\ExternalServiceProviderResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewExternalServiceProvider extends ViewRecord
{
    protected static string $resource = ExternalServiceProviderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm'),
            OperationsHistoryAction::make(),
        ];
    }
}
