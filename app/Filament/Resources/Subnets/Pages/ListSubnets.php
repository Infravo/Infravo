<?php

namespace App\Filament\Resources\Subnets\Pages;

use App\Filament\Imports\SubnetImporter;
use App\Filament\Resources\Subnets\SubnetResource;
use App\Filament\SpreadsheetImportAction;
use App\Models\Subnet;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ListSubnets extends ListRecords
{
    use HasPageHeader;

    protected static string $resource = SubnetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SpreadsheetImportAction::make('importSubnets')->label(__('Import subnets'))->color('gray')
                ->modalHeading(__('Import subnets'))
                ->modalDescription(__('XLSX, CSV or TSV, at most 2,000 data rows and 10 MB. Map the columns of your file below; only the subnet is required, as CIDR (192.168.10.0/24) or as network address with a subnet mask column. Existing subnets with the same CIDR are updated. Mask, address range and broadcast are calculated, and rows without a subnet are skipped.'))
                ->importer(SubnetImporter::class)->syncRowLimit(2000)->maxFileSize(10240)
                ->authorize(fn (): bool => Gate::allows('import', Subnet::class))
                ->beforeImport(fn () => Gate::authorize('import', Subnet::class)),
            CreateAction::make(),
        ];
    }
}
