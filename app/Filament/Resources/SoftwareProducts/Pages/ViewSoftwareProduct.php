<?php

namespace App\Filament\Resources\SoftwareProducts\Pages;

use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewSoftwareProduct extends ViewRecord
{
    protected static string $resource = SoftwareProductResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()->size('sm'), OperationsHistoryAction::make()];
    }
}
