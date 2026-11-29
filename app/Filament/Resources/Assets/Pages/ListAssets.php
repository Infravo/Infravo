<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\AssetImportAction;
use App\Filament\Imports\AssetImporter;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\TableExport;
use App\Models\Asset;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ListAssets extends ListRecords
{
    use HasPageHeader;

    protected static string $resource = AssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            TableExport::make('inventar'),
            AssetImportAction::make()->label(__('Import CSV / XLSX'))
                ->importer(AssetImporter::class)->authorize(fn () => Gate::allows('import', Asset::class)),
        ];
    }
}
