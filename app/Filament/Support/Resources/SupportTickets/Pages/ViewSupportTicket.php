<?php

namespace App\Filament\Support\Resources\SupportTickets\Pages;

use App\Filament\OperationsAttachmentActions;
use App\Filament\Support\Resources\SupportTickets\SupportTicketResource;
use Filament\Resources\Pages\ViewRecord;

class ViewSupportTicket extends ViewRecord
{
    protected static string $resource = SupportTicketResource::class;

    protected function getHeaderActions(): array
    {
        return [OperationsAttachmentActions::uploadAction()];
    }
}
