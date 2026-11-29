<?php

namespace App\Notifications;

use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Mail\MailTemplates;
use App\Models\ProcurementRequest;
use App\Models\User;
use App\ProcurementAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

class ProcurementNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $requestId, public int $revision, public string $number, public string $title, public string $headline, public string $recipientKind = 'participant')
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
        $request = ProcurementRequest::find($this->requestId);
        $recipient = $notifiable instanceof User ? $notifiable->fresh() : null;

        return $recipient instanceof User && $request !== null && $request->revision === $this->revision && Gate::forUser($recipient)->allows('view', $request)
            && ($this->recipientKind !== 'approver' || $request->canDecideOrderApproval($recipient));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $panel = ProcurementAccess::canReadAll($notifiable) ? 'infravo' : 'support';

        return self::mail($this->number, $this->title, __($this->headline), ProcurementRequestResource::getUrl('view', ['record' => $this->requestId], panel: $panel));
    }

    public static function mail(string $number, string $title, string $headline, string $url): MailMessage
    {
        return MailTemplates::compose('procurement', ['heading' => $headline, 'number' => $number, 'title' => $title], $url, [
            ['type' => 'card', 'title' => $number.' · '.$title],
        ], heading: $headline, eyebrow: __('Procurement · :number', ['number' => $number]));
    }

    public static function sampleMail(string $key): MailMessage
    {
        $sample = MailTemplates::sample('procurement');

        return self::mail($sample['number'], $sample['title'], $sample['heading'], url('/'));
    }
}
