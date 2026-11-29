<?php

namespace App\Notifications;

use App\Filament\Resources\SupportTickets\SupportTicketResource as InfravoTicketResource;
use App\Filament\Support\Resources\SupportApprovals\SupportApprovalResource;
use App\Filament\Support\Resources\SupportTickets\SupportTicketResource;
use App\Mail\MailTemplates;
use App\Models\SupportTicket;
use App\Models\User;
use App\ProcurementApproval;
use App\SupportAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

class SupportTicketNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $ticketId, public string $number, public string $subject, public string $headline, public string $message, public string $recipientKind = 'requester', public ?int $approvalRevision = null)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        app(PermissionRegistrar::class)->clearPermissionsCollection();
        $recipient = $notifiable instanceof User ? $notifiable->fresh() : null;
        $ticket = SupportTicket::find($this->ticketId);

        if ($ticket === null || ! $recipient instanceof User || ($this->approvalRevision !== null && $ticket->approval_revision !== $this->approvalRevision)) {
            return false;
        }
        if ($this->recipientKind === 'approver') {
            $request = $ticket->procurementRequest;

            return $ticket->approval_status === 'pending' && SupportAccess::canReviewApproval($recipient, $ticket)
                && ($request === null || ProcurementApproval::canCover($recipient, $request->total_cents, [$request->requester_id, $request->created_by_id]));
        }

        return $ticket !== null && $recipient instanceof User && $ticket->requester_id === $recipient->id
            && (SupportAccess::isEmployee($recipient) || SupportAccess::canReadAll($recipient))
            && Gate::forUser($recipient)->allows('view', $ticket);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $isInfravoRequester = $this->recipientKind !== 'approver' && $notifiable instanceof User && SupportAccess::canReadAll($notifiable);
        $resource = $this->recipientKind === 'approver' ? SupportApprovalResource::class
            : ($isInfravoRequester ? InfravoTicketResource::class : SupportTicketResource::class);

        return self::mail($this->recipientKind === 'approver' ? 'support_approval' : 'support_ticket', $this->number, $this->subject, __($this->headline), __($this->message),
            $resource::getUrl('view', ['record' => $this->ticketId], panel: $isInfravoRequester ? 'infravo' : 'support'));
    }

    public static function mail(string $key, string $number, string $subject, string $headline, string $message, string $url): MailMessage
    {
        return MailTemplates::compose($key, ['heading' => $headline, 'ticket' => $number, 'subject' => $subject], $url, [
            ['type' => 'card', 'title' => $number.': '.$subject, 'text' => $message],
        ], heading: $headline, eyebrow: 'Ticket · '.$number);
    }

    public static function sampleMail(string $key): MailMessage
    {
        $sample = MailTemplates::sample($key);

        return self::mail($key, $sample['ticket'], $sample['subject'], $sample['heading'],
            $key === 'support_approval' ? __("Max Example requests approval of a notebook.\nPlease review the request.") : __("We have reviewed your request and provided a solution.\nPlease test the connection and get in touch if problems persist."), url('/'));
    }
}
