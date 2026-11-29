<?php

namespace App\Filament\Resources\Subnets\Pages;

use App\Filament\Imports\IpAddressImporter;
use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Filament\Resources\Subnets\SubnetResource;
use App\Models\IpAddress;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;
use RomanSulzhyk\FilamentImport\Actions\ExcelImportAction;

class ViewSubnet extends ViewRecord
{
    use HasPageHeader;

    protected static string $resource = SubnetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm'),
            Action::make('addresses')->label(__('IP addresses'))->color('gray')->outlined()->size('sm')->visible(fn (): bool => IpAddressResource::canViewAny())
                ->url(fn (): string => IpAddressResource::getUrl('index', ['tableFilters' => ['subnet' => ['value' => $this->getRecord()->getKey()]]])),
            ExcelImportAction::make('importIpAddresses')->label(__('Import IP addresses'))->color('gray')->outlined()->size('sm')
                ->modalHeading(__('Import IP addresses into :cidr', ['cidr' => $this->getRecord()->cidr]))
                ->modalDescription(__('XLSX, CSV or TSV, at most 2,000 data rows and 10 MB. IP address is required; allocation type, status, hostname, MAC address and note are optional. Allocation type: Static or DHCP; with configured ranges the address must fall within them. Available/Reserved/Assigned are accepted as status. Existing addresses in this subnet are updated. Missing or empty allocation type and status values stay unchanged; empty optional text fields clear the previous value.'))
                ->importer(IpAddressImporter::class)
                ->importerOptions(fn (): array => ['subnet_id' => $this->getRecord()->getKey()])
                ->syncRowLimit(2000)->maxFileSize(10240)
                ->authorize(fn (): bool => Gate::allows('view', $this->getRecord()) && Gate::allows('import', IpAddress::class))
                ->beforeImport(function (): void {
                    Gate::authorize('view', $this->getRecord());
                    Gate::authorize('import', IpAddress::class);
                }),
            OperationsHistoryAction::make(),
        ];
    }
}
