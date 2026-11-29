<?php

namespace App\Filament\Resources\IntuneScripts\Pages;

use App\Filament\Resources\IntuneScripts\IntuneScriptResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageIntuneScripts extends ManageRecords
{
    protected static string $resource = IntuneScriptResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->modalWidth('7xl'),
        ];
    }
}
