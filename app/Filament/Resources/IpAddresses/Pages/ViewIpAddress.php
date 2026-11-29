<?php

namespace App\Filament\Resources\IpAddresses\Pages;

use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ViewIpAddress extends ViewRecord
{
    use HasPageHeader;

    protected static string $resource = IpAddressResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm'),
            OperationsHistoryAction::make(),
        ];
    }
}
