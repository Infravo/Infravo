<?php

namespace App\Filament\Resources\DirectoryUsers\Pages;

use App\Filament\Resources\DirectoryUsers\DirectoryUserResource;
use App\Filament\TableExport;
use Filament\Resources\Pages\ListRecords;

class ListDirectoryUsers extends ListRecords
{
    protected static string $resource = DirectoryUserResource::class;

    protected function getHeaderActions(): array
    {
        return [TableExport::make('mitarbeiter')];
    }
}
