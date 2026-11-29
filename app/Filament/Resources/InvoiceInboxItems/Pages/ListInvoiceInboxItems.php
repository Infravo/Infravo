<?php

namespace App\Filament\Resources\InvoiceInboxItems\Pages;

use App\Filament\Resources\InvoiceInboxItems\InvoiceInboxItemResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListInvoiceInboxItems extends ListRecords
{
    protected static string $resource = InvoiceInboxItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('Upload invoice'))->icon('heroicon-o-arrow-up-tray'),
        ];
    }
}
