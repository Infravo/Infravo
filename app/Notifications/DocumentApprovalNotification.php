<?php

namespace App\Notifications;

use App\ApplicationSettings;
use App\Eur;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use App\Locales;
use App\Mail\MailTemplates;
use App\Models\DocumentApproval;
use App\Models\User;
use Carbon\Carbon;
use Filament\Actions\Action;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

class DocumentApprovalNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $documentId, public int $revision, public string $expectedStatus, public string $kind)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        app(PermissionRegistrar::class)->clearPermissionsCollection();
        $record = DocumentApproval::find($this->documentId);
        $user = $notifiable instanceof User ? $notifiable->fresh() : null;
        if ($record === null || $user === null || $record->revision !== $this->revision
            || $record->status !== $this->expectedStatus || ! Gate::forUser($user)->allows('view', $record)) {
            return false;
        }
        if (in_array($this->kind, ['requested', 'reminder', 'deadline_three', 'deadline_one', 'last_day', 'overdue', 'review_due'], true)
            && $record->approver_id === $user->id) {
            return $record->canDecide($user);
        }

        return true;
    }

    public function headline(): string
    {
        return match ($this->kind) {
            'requested' => __('Your approval is needed'),
            'reminder' => __('Reminder about your approval'),
            'deadline_three' => __('The deadline ends soon'),
            'deadline_one' => __('Only one day left until the deadline'),
            'last_day' => __('The deadline ends today'),
            'overdue' => __('The payment or discount deadline has passed'),
            'review_due' => __('The internal review deadline has been reached'),
            'approval_blocked' => __('The approver needs to be reassigned'),
            'approved' => __('Document approved'),
            'rejected' => __('Document rejected'),
            'changes_requested' => __('Query about the document'),
            'expired' => __('Quote expired'),
            'handed_over' => __('Invoice handed over to accounting'),
            'ordered' => __('Order placed'),
            'completed' => __('Record completed'),
            'cancelled' => __('Record cancelled'),
            default => __('New comment on the document'),
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        $record = DocumentApproval::findOrFail($this->documentId);
        $isOffer = $record->type === 'offer';
        $facts = [
            [__('Net amount'), Eur::format($record->net_cents)], [__('Gross amount'), Eur::format($record->gross_cents)], [__('Cost center'), (string) $record->cost_center],
            [$isOffer ? __('Quote valid until') : __('Payment due date'), Locales::date(Carbon::parse($isOffer ? $record->valid_until : $record->payment_due_on))],
            ...($record->discount_due_on ? [[__('Discount deadline'), Locales::date(Carbon::parse($record->discount_due_on))]] : []),
            [__('Status'), __(DocumentApproval::STATUSES[$record->status])],
        ];

        return self::mail($this->kind, $this->headline(), $record->number, (string) $notifiable->name, $record->title,
            __(':supplier · :type :reference', ['supplier' => $record->supplier_name, 'type' => __(DocumentApproval::TYPES[$record->type]), 'reference' => $record->reference]), $facts, $record->reviewer_name,
            DocumentApprovalResource::getUrl('view', ['record' => $record], panel: 'infravo'));
    }

    /** @param list<array{0:string,1:string}> $facts */
    public static function mail(string $kind, string $headline, string $number, string $recipientName, string $title, string $subtitle, array $facts, ?string $reviewer, string $url): MailMessage
    {
        $app = app(ApplicationSettings::class)->name();
        $lead = match (true) {
            $kind === 'requested' => __('IT has reviewed the document. Please look at the documents and make your decision in :app.', ['app' => $app]),
            $kind === 'approval_blocked' => __('The previously assigned person can no longer approve this amount. Please check the assignment and the job title limit.'),
            $kind === 'expired' => __('The quote has expired. A valid quote and a new review are required before placing an order.'),
            in_array($kind, ['reminder', 'deadline_three', 'deadline_one', 'last_day', 'overdue', 'review_due'], true) => __('Your decision is still pending. Please note the deadline below.'),
            default => __('The record has been updated. You can find the current state and all comments in :app.', ['app' => $app]),
        };

        return MailTemplates::compose('document_approval', ['heading' => $headline, 'number' => $number, 'name' => $recipientName, 'title' => $title], $url, [
            ['type' => 'text', 'text' => $lead],
            ['type' => 'card', 'title' => $title, 'subtitle' => $subtitle, 'rows' => $facts],
            ...($reviewer ? [['type' => 'text', 'text' => __('IT-reviewed by :name.', ['name' => $reviewer])]] : []),
        ], heading: $headline, eyebrow: __('Document approval · :number', ['number' => $number]));
    }

    public static function sampleMail(string $key): MailMessage
    {
        $sample = MailTemplates::sample('document_approval');

        return self::mail('requested', $sample['heading'], $sample['number'], $sample['name'], $sample['title'], __('Example Systems Ltd · Quote AN-2026-118'),
            [[__('Net amount'), Eur::format(420000)], [__('Gross amount'), Eur::format(499800)], [__('Cost center'), '4711'], [__('Quote valid until'), Locales::date(Carbon::create(2026, 11, 30))], [__('Status'), __('Awaiting approval')]], 'Ina IT', url('/'));
    }

    public function toDatabase(object $notifiable): array
    {
        return \Filament\Notifications\Notification::make()->title($this->headline())->body(__('Document approval :id', ['id' => $this->documentId]))
            ->icon('heroicon-o-document-check')
            ->actions([Action::make('viewDocument')->label(__('Open document'))->button()
                ->url(DocumentApprovalResource::getUrl('view', ['record' => $this->documentId], panel: 'infravo'))])
            ->getDatabaseMessage();
    }
}
