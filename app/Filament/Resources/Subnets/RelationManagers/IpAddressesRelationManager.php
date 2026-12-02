<?php

namespace App\Filament\Resources\Subnets\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The recorded IP addresses of a subnet on its detail page, searchable and filterable like the IP address list. */
class IpAddressesRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'ipAddresses';

    protected static ?string $targetResource = IpAddressResource::class;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('IP addresses');
    }

    public function table(Table $table): Table
    {
        $table = parent::table($table);
        // Every row belongs to this subnet, so its column and filter would only repeat the page.
        $table->getColumn('subnet.name')?->hidden();
        $table->getFilter('subnet')?->hidden();

        return $table->emptyStateDescription(__('No IP addresses are recorded in this subnet yet.'));
    }
}
