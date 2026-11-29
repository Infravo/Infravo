<?php

namespace App\Filament\Support\Resources\SupportTickets\Pages;

use App\DomainAttachments;
use App\Filament\Support\Resources\SupportTickets\SupportTicketResource;
use App\Models\SupportTicket;
use App\TicketAssets;
use App\TicketSoftware;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CreateSupportTicket extends CreateRecord
{
    protected static string $resource = SupportTicketResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return __('New ticket');
    }

    public function getSubheading(): ?string
    {
        return __('Requester: :name', ['name' => Filament::auth()->user()?->name]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        Gate::authorize('create', SupportTicket::class);
        try {
            $ticket = DB::transaction(function () use ($data): SupportTicket {
                $employeeContext = Filament::getCurrentPanel()->getId() === 'support';
                $ids = TicketAssets::validateSelection(Filament::auth()->user(), $data['asset_ids'] ?? [], $employeeContext);
                $softwareIds = TicketSoftware::validateSelection(Filament::auth()->user(), $data['software_ids'] ?? [], $employeeContext);
                $ticket = new SupportTicket(Arr::only($data, ['subject', 'description', 'category', 'priority']));
                $ticket->requester()->associate(Filament::auth()->user());
                $ticket->status = 'new';
                $ticket->assignee_id = null;
                $ticket->save();
                TicketAssets::sync($ticket, $ids, $employeeContext, true);
                TicketSoftware::sync($ticket, $softwareIds, $employeeContext, true);
                foreach (array_slice(array_values($data['attachment_files'] ?? []), 0, 5) as $file) {
                    DomainAttachments::upload($ticket, $file);
                }

                return $ticket;
            });
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => ['data.'.$field => $messages])->all());
        }

        return $ticket;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
