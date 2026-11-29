<?php

namespace App\Filament\Resources\InvoiceRoutingRules\Pages;

use App\Filament\Resources\InvoiceRoutingRules\InvoiceRoutingRuleResource;
use Filament\Resources\Pages\ManageRecords;

class ManageInvoiceRoutingRules extends ManageRecords
{
    protected static string $resource = InvoiceRoutingRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
