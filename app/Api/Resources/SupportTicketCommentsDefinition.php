<?php

namespace App\Api\Resources;

use App\Api\ApiResourceDefinition;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\SupportAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Public ticket messages: read and add (no editing, no deleting). Permissions follow the ticket. */
class SupportTicketCommentsDefinition extends ApiResourceDefinition
{
    public function slug(): string
    {
        return 'support-ticket-comments';
    }

    public function model(): string
    {
        return SupportTicketComment::class;
    }

    public function label(): string
    {
        return 'Ticket messages';
    }

    public function fields(): array
    {
        return [
            'id' => 'integer', 'support_ticket_id' => 'integer', 'author_id' => 'integer', 'author_name' => 'string',
            'is_agent' => 'boolean', 'body' => 'string', 'created_at' => 'datetime',
        ];
    }

    public function writable(): array
    {
        return [];
    }

    public function virtualWritable(): array
    {
        return ['support_ticket_id', 'body'];
    }

    public function canCreate(): bool
    {
        return true;
    }

    public function canUpdate(): bool
    {
        return false;
    }

    public function filters(): array
    {
        return ['support_ticket_id', 'author_id'];
    }

    public function authorizeModel(): string
    {
        return SupportTicket::class;
    }

    public function authorizeTarget(Model $record): Model
    {
        return $record->ticket;
    }

    public function scope(Builder $query, User $user): Builder
    {
        return $query->whereIn('support_ticket_id', (new SupportTicketsDefinition)->scope(SupportTicket::query(), $user)->select('support_tickets.id'));
    }

    public function authorizeCreate(User $user, array $data): void
    {
        $this->ticketFor($user, $data)->exists();
    }

    public function store(User $user, array $data): Model
    {
        $ticket = $this->ticketFor($user, $data);
        $comment = new SupportTicketComment(['body' => (string) ($data['body'] ?? '')]);
        $comment->is_agent = SupportAccess::canManage($user);
        $comment->author()->associate($user);
        $comment->author_name = $user->name;
        $ticket->comments()->save($comment);

        return $comment;
    }

    private function ticketFor(User $user, array $data): SupportTicket
    {
        if (blank($data['support_ticket_id'] ?? null)) {
            throw ValidationException::withMessages(['support_ticket_id' => 'Please specify the ticket.']);
        }
        if (! is_string($data['body'] ?? null) || trim($data['body']) === '') {
            throw ValidationException::withMessages(['body' => 'Please enter a message.']);
        }
        $ticket = (new SupportTicketsDefinition)->scope(SupportTicket::query(), $user)->findOrFail($data['support_ticket_id']);
        Gate::forUser($user)->authorize('comment', $ticket);

        return $ticket;
    }
}
