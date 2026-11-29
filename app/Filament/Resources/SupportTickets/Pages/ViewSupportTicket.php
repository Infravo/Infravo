<?php

namespace App\Filament\Resources\SupportTickets\Pages;

use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Filament\SupportApprovalActions;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewSupportTicket extends ViewRecord
{
    protected static string $resource = SupportTicketResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()->color('primary')->size('sm'), OperationsHistoryAction::make(), SupportApprovalActions::assignApprover(), OperationsAttachmentActions::uploadAction()];
    }
}
