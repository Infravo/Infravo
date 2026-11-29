<?php

namespace App\Filament\Support\Resources\ProcurementRequests\Pages;

use App\Filament\Support\Resources\ProcurementRequests\ProcurementRequestResource;
use Filament\Actions\CreateAction;

class ListProcurementRequests extends \App\Filament\Resources\ProcurementRequests\Pages\ListProcurementRequests
{
    protected static string $resource = ProcurementRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('Request procurement'))];
    }
}
