<?php

namespace App\Filament\Resources\DeviceHandovers\Pages;

use App\Filament\Resources\DeviceHandovers\DeviceHandoverResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDeviceHandovers extends ListRecords
{
    protected static string $resource = DeviceHandoverResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
