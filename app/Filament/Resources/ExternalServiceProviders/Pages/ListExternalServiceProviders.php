<?php

namespace App\Filament\Resources\ExternalServiceProviders\Pages;

use App\Filament\Resources\ExternalServiceProviders\ExternalServiceProviderResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListExternalServiceProviders extends ListRecords
{
    protected static string $resource = ExternalServiceProviderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
