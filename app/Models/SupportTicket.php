<?php

namespace App\Models;

use App\DomainAttachments;
use App\Locales;
use App\Notifications\SupportTicketNotification;
use App\ProcurementApproval;
use App\SupportAccess;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Permission\PermissionRegistrar;

class SupportTicket extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, LogsActivity;

    public const array STATUSES = ['new' => 'New', 'in_progress' => 'In progress', 'waiting' => 'Waiting for reply', 'resolved' => 'Resolved', 'closed' => 'Closed'];

    public const array STATUS_COLORS = ['new' => 'info', 'in_progress' => 'primary', 'waiting' => 'warning', 'resolved' => 'success', 'closed' => 'gray'];

    public const array PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    public const array CATEGORIES = ['technical' => 'Technical problem', 'software' => 'Software request', 'hardware' => 'Hardware request', 'access' => 'Access and permissions', 'other' => 'Other'];

    public const array APPROVAL_STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];

    private const array APPROVAL_FIELDS = ['approver_id', 'approval_status', 'approval_revision', 'approval_decided_by', 'approval_decided_by_name', 'approval_decided_at', 'approval_reason', 'approval_job_title_id', 'approval_job_title_name', 'approval_job_title_revision', 'approval_authority_revision', 'approval_limit_cents'];

    private bool $writingApprovalDecision = false;

    protected $fillable = ['subject', 'description', 'category', 'status', 'priority', 'assignee_id'];

    protected $attributes = ['status' => 'new', 'priority' => 'normal'];

    protected function casts(): array
    {
        return ['requester_id' => 'integer', 'assignee_id' => 'integer', 'approver_id' => 'integer', 'approval_revision' => 'integer', 'approval_decided_by' => 'integer', 'approval_decided_at' => 'datetime', 'approval_job_title_id' => 'integer', 'approval_job_title_revision' => 'integer', 'approval_authority_revision' => 'integer', 'approval_limit_cents' => 'integer'];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk(DomainAttachments::DISK)->storeConversionsOnDisk(DomainAttachments::DISK)
            ->acceptsMimeTypes(['application/pdf', 'image/png', 'image/jpeg']);
    }

    public function save(array $options = []): bool
    {
        if (! $this->exists || $this->writingApprovalDecision || ($this->category !== 'hardware' && $this->getRawOriginal('category') !== 'hardware')) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options): bool {
            $current = self::lockForUpdate()->findOrFail($this->id);
            if ($current->approval_revision !== (int) $this->getRawOriginal('approval_revision') || $current->approval_status !== $this->getRawOriginal('approval_status')) {
                throw ValidationException::withMessages(['status' => __('The hardware approval has been changed in the meantime. Please reload the ticket.')]);
            }

            return parent::save($options);
        }, 3);
    }

    protected static function booted(): void
    {
        static::saving(function (self $ticket): void {
            if ($ticket->exists && ! $ticket->writingApprovalDecision && $ticket->isDirty(self::APPROVAL_FIELDS)) {
                throw ValidationException::withMessages(['approval_status' => __('The approval can only be decided by the responsible manager.')]);
            }
            Validator::make($ticket->getAttributes(), [
                'requester_id' => ['required', 'integer', 'exists:users,id'],
                'assignee_id' => ['nullable', 'integer', 'exists:users,id'],
                'subject' => ['required', 'string', 'max:255'],
                'description' => ['required', 'string', 'max:100000'],
                'status' => ['required', 'in:'.implode(',', array_keys(self::STATUSES))],
                'priority' => ['required', 'in:'.implode(',', array_keys(self::PRIORITIES))],
                'category' => [$ticket->exists && $ticket->getRawOriginal('category') === null && ! $ticket->isDirty('category') ? 'nullable' : 'required', 'in:'.implode(',', array_keys(self::CATEGORIES))],
            ], ['category.required' => __('Please select a category.'), 'category.in' => __('Please select a valid category.')])->validate();
            $ticket->subject = trim(str_replace(["\r", "\n"], ' ', $ticket->subject));
            $ticket->description = SupportTicketComment::sanitizeRichBody($ticket->description);
            Validator::make(['description' => SupportTicketComment::plainBody($ticket->description)], [
                'description' => ['required', 'max:10000'],
            ], ['description.required' => __('Please describe your request.'), 'description.max' => __('The description may contain at most 10,000 characters.')])->validate();
            if ($ticket->exists && $ticket->isDirty('requester_id')) {
                throw ValidationException::withMessages(['requester_id' => __('The requester cannot be changed.')]);
            }
            $ticket->synchronizeApproval();
            if (! array_key_exists($ticket->status, $ticket->availableStatuses())) {
                throw ValidationException::withMessages(['status' => __('Hardware requests can only be worked on or resolved after approval. Rejected requests can be closed.')]);
            }
            if ($ticket->assignee_id !== null && $ticket->isDirty('assignee_id') && ! SupportAccess::canManage(User::findOrFail($ticket->assignee_id))) {
                throw ValidationException::withMessages(['assignee_id' => __('Please select an authorised support agent.')]);
            }
        });
        static::created(function (self $ticket): void {
            $ticket->notifyApprover();
        });
        static::updated(function (self $ticket): void {
            $locale = $ticket->requester?->preferredLocale();
            $label = fn (string $text): string => __($text, [], $locale);
            $lines = [];
            if ($ticket->wasChanged('status')) {
                $lines[] = __('Status: :from → :to', ['from' => $label(self::STATUSES[$ticket->getOriginal('status')]), 'to' => $label(self::STATUSES[$ticket->status])], $locale);
            }
            if ($ticket->wasChanged('priority')) {
                $lines[] = __('Priority: :from → :to', ['from' => $label(self::PRIORITIES[$ticket->getOriginal('priority')]), 'to' => $label(self::PRIORITIES[$ticket->priority])], $locale);
            }
            if ($ticket->wasChanged('assignee_id')) {
                $lines[] = __('Responsible: :name', ['name' => $ticket->assignee()->value('name') ?? $label('Not yet assigned')], $locale);
            }
            if ($ticket->wasChanged('category')) {
                $lines[] = __('Category: :category', ['category' => $label(self::CATEGORIES[$ticket->category] ?? 'Not assigned')], $locale);
            }
            if ($ticket->wasChanged('approval_revision')) {
                $ticket->notifyApprover();
                $lines[] = $ticket->approver_id === null
                    ? $label('Hardware approval is required again. No manager with approval rights is assigned.')
                    : $label('Hardware approval is required again.');
            }
            if ($ticket->wasChanged('approval_status') && in_array($ticket->approval_status, ['approved', 'rejected'], true)) {
                $message = $ticket->approval_status === 'approved'
                    ? __('Hardware request approved by :name.', ['name' => $ticket->approval_decided_by_name], $locale)
                    : __('Hardware request rejected by :name.', ['name' => $ticket->approval_decided_by_name], $locale);
                if ($ticket->approval_reason !== null) {
                    $message .= "\n".$ticket->approval_reason;
                }
                $ticket->notifyRequester('Hardware approval decided', $message, $ticket->approval_revision);
            } elseif ($lines !== []) {
                $ticket->notifyRequester('Ticket updated', implode("\n", $lines));
            }
        });
    }

    private function synchronizeApproval(): void
    {
        if ($this->writingApprovalDecision) {
            return;
        }
        if ($this->exists && $this->getRawOriginal('category') === 'hardware' && $this->category !== 'hardware') {
            throw ValidationException::withMessages(['category' => __('Hardware requests keep their category and approval requirement.')]);
        }
        if ($this->category !== 'hardware') {
            if (! $this->exists) {
                $this->forceFill(array_fill_keys(self::APPROVAL_FIELDS, null));
                $this->approval_revision = 0;
            }

            return;
        }
        $requester = $this->requester()->first();
        $approver = $requester?->supportApprover;
        $approverId = $approver !== null && $approver->id !== $this->requester_id && SupportAccess::isApprover($approver) ? $approver->id : null;
        if (! $this->exists || $this->isDirty(['category', 'subject', 'description', 'procurement_fingerprint']) || $this->approver_id !== $approverId) {
            if ($this->exists && ! $this->isDirty('status') && ! in_array($this->status, ['new', 'waiting'], true)) {
                $this->status = 'new';
            }
            $this->forceFill([
                'approver_id' => $approverId, 'approval_status' => 'pending',
                'approval_revision' => ($this->exists ? $this->approval_revision : 0) + 1,
                'approval_decided_by' => null, 'approval_decided_by_name' => null, 'approval_decided_at' => null, 'approval_reason' => null,
                'approval_job_title_id' => null, 'approval_job_title_name' => null, 'approval_job_title_revision' => null, 'approval_authority_revision' => null, 'approval_limit_cents' => null,
            ]);
        }
    }

    /** @return array<string, string> */
    public function availableStatuses(): array
    {
        if ($this->category !== 'hardware' || $this->approval_status === 'approved') {
            return Locales::labels(self::STATUSES);
        }

        return array_intersect_key(Locales::labels(self::STATUSES), array_flip($this->approval_status === 'rejected' ? ['new', 'waiting', 'closed'] : ['new', 'waiting']));
    }

    public function categoryLabel(): string
    {
        return __(self::CATEGORIES[$this->category] ?? 'Not assigned');
    }

    public function approvalLabel(): string
    {
        if ($this->category !== 'hardware') {
            return __('Not required');
        }

        return $this->approval_status === 'pending' && $this->approver_id === null
            ? __('Pending – manager missing') : __(self::APPROVAL_STATUSES[$this->approval_status] ?? 'Pending');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function decideApproval(User $actor, bool $approved, mixed $reason = null, ?int $expectedRevision = null): void
    {
        $expectedRevision ??= $this->approval_revision;
        DB::transaction(function () use ($actor, $approved, $reason, $expectedRevision): void {
            $request = ProcurementRequest::where('support_ticket_id', $this->id)->lockForUpdate()->first();
            $requesterId = self::whereKey($this->id)->value('requester_id');
            User::whereKey($requesterId)->lockForUpdate()->firstOrFail();
            $ticket = self::lockForUpdate()->findOrFail($this->id);
            app(PermissionRegistrar::class)->clearPermissionsCollection();
            $actor = $actor->fresh();
            abort_unless($actor !== null && SupportAccess::canReviewApproval($actor, $ticket), 403);
            if ($ticket->approval_revision !== $expectedRevision) {
                throw ValidationException::withMessages(['reason' => __('The request has been changed. Please reload and check the current state again.')]);
            }
            if ($ticket->approval_status !== 'pending') {
                throw ValidationException::withMessages(['reason' => __('This request has already been decided.')]);
            }
            Validator::make(['reason' => $reason], ['reason' => [$approved ? 'nullable' : 'required', 'string', 'max:2000']], [
                'reason.required' => __('Please give a reason for the rejection.'), 'reason.string' => __('Please enter a reason as text.'), 'reason.max' => __('The reason may contain at most 2,000 characters.'),
            ])->validate();
            $ticket->writingApprovalDecision = true;
            if ($request !== null && $approved) {
                $ticket->forceFill(ProcurementApproval::snapshot($actor, $request->total_cents, [$request->requester_id, $request->created_by_id]));
            }
            $ticket->forceFill([
                'approval_status' => $approved ? 'approved' : 'rejected', 'approval_decided_by' => $actor->id,
                'approval_decided_by_name' => $actor->name, 'approval_decided_at' => now(), 'approval_reason' => filled($reason) ? trim($reason) : null,
            ]);
            try {
                $ticket->save();
            } finally {
                $ticket->writingApprovalDecision = false;
            }
            activity('support_tickets')->performedOn($ticket)->causedBy($actor)->event($approved ? 'approved' : 'rejected')
                ->withProperties(['approval_revision' => $ticket->approval_revision, 'decision' => $ticket->approval_status,
                    'decided_by_id' => $actor->id, 'decided_by_name' => $actor->name, 'reason' => $ticket->approval_reason,
                    'procurement_request_id' => $request?->id, 'total_cents' => $request?->total_cents,
                    ...$ticket->only(['approval_job_title_id', 'approval_job_title_name', 'approval_job_title_revision', 'approval_authority_revision', 'approval_limit_cents'])])
                ->log($approved ? 'Hardware request approved' : 'Hardware request rejected');
        }, 3);
        $this->refresh();
    }

    public function notifyApprover(): void
    {
        if ($this->category !== 'hardware' || $this->approval_status !== 'pending') {
            return;
        }
        $approver = $this->approver()->first();
        if ($approver !== null && SupportAccess::canReviewApproval($approver, $this)) {
            $approver->notify(new SupportTicketNotification($this->id, $this->number, $this->subject, 'Hardware approval requested',
                __(':name requests approval of a hardware request.', ['name' => $this->requester()->value('name')], $approver->preferredLocale()), 'approver', $this->approval_revision));
        }
    }

    protected function number(): Attribute
    {
        return Attribute::make(get: fn (): string => 'SUP-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT));
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function procurementRequest(): HasOne
    {
        return $this->hasOne(ProcurementRequest::class);
    }

    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'asset_support_ticket')->withTimestamps();
    }

    public function softwareProducts(): BelongsToMany
    {
        return $this->belongsToMany(SoftwareProduct::class, 'software_product_support_ticket')->withTimestamps();
    }

    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'support_ticket_task')->withTimestamps();
    }

    public function comments(): HasMany
    {
        return $this->hasMany(SupportTicketComment::class)->latest('id');
    }

    public function notifyRequester(string $headline, string $message, ?int $approvalRevision = null): void
    {
        $requester = $this->requester;
        if ($requester instanceof User && auth()->id() !== $requester->id
            && (SupportAccess::isEmployee($requester) || SupportAccess::canReadAll($requester))
            && Gate::forUser($requester)->allows('view', $this)) {
            $requester->notify(new SupportTicketNotification($this->id, $this->number, $this->subject, $headline, $message, 'requester', $approvalRevision));
        }
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('support_tickets')->logOnly(['subject', 'category', 'status', 'priority', 'assignee_id', 'approver_id', 'approval_status', 'approval_revision', 'approval_decided_by'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
