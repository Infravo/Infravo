<?php

namespace App\Filament\Resources\ExternalServiceProviders\Pages;

use App\Filament\Resources\ExternalServiceProviders\ExternalServiceProviderResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditExternalServiceProvider extends EditRecord
{
    protected static string $resource = ExternalServiceProviderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            ExternalServiceProviderResource::deleteAction(),
        ];
    }
}
