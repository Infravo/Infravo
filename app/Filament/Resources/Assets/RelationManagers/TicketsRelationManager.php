<?php

namespace App\Filament\Resources\Assets\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use Illuminate\Database\Eloquent\Model;

class TicketsRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'tickets';

    protected static ?string $targetResource = SupportTicketResource::class;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Tickets');
    }
}
