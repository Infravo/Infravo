<?php

namespace App\Filament\Resources\SupportTickets\Pages;

use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Filament\Support\Resources\SupportTickets\Pages\CreateSupportTicket as EmployeeCreateSupportTicket;
use App\Filament\Support\Resources\SupportTickets\SupportTicketResource as EmployeeTicketResource;
use Filament\Schemas\Schema;

class CreateSupportTicket extends EmployeeCreateSupportTicket
{
    protected static string $resource = SupportTicketResource::class;

    public function form(Schema $schema): Schema
    {
        return EmployeeTicketResource::form($schema);
    }
}
