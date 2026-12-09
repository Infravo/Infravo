<?php

namespace App\Filament\Resources\SoftwareAdvisoryMatches\Pages;

use App\Filament\Resources\SoftwareAdvisoryMatches\SoftwareAdvisoryMatchResource;
use Filament\Resources\Pages\ViewRecord;

class ViewSoftwareAdvisoryMatch extends ViewRecord
{
    protected static string $resource = SoftwareAdvisoryMatchResource::class;

    protected function getHeaderActions(): array
    {
        return [SoftwareAdvisoryMatchResource::reviewAction()->color('primary')->size('sm')];
    }
}
