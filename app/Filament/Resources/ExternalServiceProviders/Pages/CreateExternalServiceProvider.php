<?php

namespace App\Filament\Resources\ExternalServiceProviders\Pages;

use App\Filament\Resources\ExternalServiceProviders\ExternalServiceProviderResource;
use Filament\Resources\Pages\CreateRecord;

class CreateExternalServiceProvider extends CreateRecord
{
    protected static string $resource = ExternalServiceProviderResource::class;
}
