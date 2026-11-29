<?php

namespace App\Models;

use App\DocumentAccess;
use App\DocumentWorkflow;
use App\DomainAttachments;
use App\Eur;
use App\InvoiceAccounting;
use App\InvoiceEmail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Permission\PermissionRegistrar;

class DocumentApproval extends OperationsRecord implements HasMedia
{
    use InteractsWithMedia;

    private bool $writingWorkflow = false;

    public const array TYPES = ['offer' => 'Quote', 'invoice' => 'Invoice', 'credit_note' => 'Credit note'];

    public const array STATUSES = ['draft' => 'IT review', 'awaiting_approval' => 'Approval pending',
        'approved' => 'Released', 'changes_requested' => 'Query', 'rejected' => 'Rejected',
        'expired' => 'Quote expired', 'ordered' => 'Ordered', 'handed_over' => 'Handed over to accounting',
        'completed' => 'Completed', 'cancelled' => 'Cancelled'];

    protected $fillable = ['supplier_id', 'title', 'type', 'supplier_name', 'reference', 'cost_center', 'net_eur', 'gross_eur',
        'issued_on', 'valid_until', 'payment_due_on', 'discount_due_on', 'review_due_on', 'approver_id',
        'procurement_request_id', 'contract_id', 'external_service_provider_id', 'budget_allocations', 'service_on',
        'source_currency', 'source_net_eur', 'source_gross_eur', 'exchange_rate', 'department_id'];

    protected $attributes = ['status' => 'draft', 'revision' => 1, 'currency' => 'EUR', 'source_currency' => 'EUR'];

    protected function casts(): array
    {
        return ['budget_allocations' => 'array', 'source_net_cents' => 'integer', 'source_gross_cents' => 'integer', 'exchange_rate' => 'decimal:8', 'revision' => 'integer', 'net_cents' => 'integer', 'gross_cents' => 'integer',
            'department_id' => 'integer', 'created_by_id' => 'integer', 'reviewer_id' => 'integer', 'approver_id' => 'integer', 'accountant_id' => 'integer',
            'current_version_id' => 'integer', 'approved_decision_id' => 'integer', 'review_snapshot' => 'array',
            'reviewed_at' => 'datetime', 'approval_requested_at' => 'datetime', 'fulfilled_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    protected function validationRules(): array
    {
        return ['supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'], 'title' => ['required', 'string', 'max:255'], 'type' => ['required', Rule::in(array_keys(self::TYPES))],
            'status' => ['required', Rule::in(array_keys(self::STATUSES))], 'supplier_name' => ['required', 'string', 'max:255'],
            'reference' => ['required', 'string', 'max:120'], 'cost_center' => ['required', 'string', 'max:120'],
            'net_cents' => ['required', 'integer', 'between:1,'.Eur::MAX_CENTS],
            'gross_cents' => ['required', 'integer', 'gte:net_cents', 'max:'.Eur::MAX_CENTS],
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'valid_until' => ['required_if:type,offer', 'nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'payment_due_on' => ['required_if:type,invoice,credit_note', 'nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'discount_due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on', 'before_or_equal:payment_due_on'],
            'review_due_on' => ['required', 'date_format:Y-m-d'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'approver_id' => ['nullable', 'integer', 'exists:users,id'],
            'external_service_provider_id' => ['nullable', 'integer', 'exists:external_service_providers,id'],
            'procurement_request_id' => ['nullable', 'integer', 'exists:procurement_requests,id'],
            'contract_id' => ['nullable', 'integer', 'exists:contracts,id'],
            'service_on' => ['nullable', 'date_format:Y-m-d'], 'budget_allocations' => ['nullable', 'json'],
            'source_currency' => ['required', Rule::in(['EUR', 'USD', 'GBP', 'CHF', 'CAD', 'AUD', 'JPY', 'SEK', 'NOK', 'DKK', 'PLN'])],
            'source_net_cents' => ['nullable', 'integer', 'between:1,'.Eur::MAX_CENTS],
            'source_gross_cents' => ['nullable', 'integer', 'gte:source_net_cents', 'max:'.Eur::MAX_CENTS],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:1000000']];
    }

    public function getSourceNetEurAttribute(): ?string
    {
        return Eur::decimal($this->source_net_cents);
    }

    public function setSourceNetEurAttribute(mixed $value): void
    {
        $this->source_net_cents = Eur::parse($value, 'source_net_eur');
    }

    public function getSourceGrossEurAttribute(): ?string
    {
        return Eur::decimal($this->source_gross_cents);
    }

    public function setSourceGrossEurAttribute(mixed $value): void
    {
        $this->source_gross_cents = Eur::parse($value, 'source_gross_eur');
    }

    public function getNetEurAttribute(): ?string
    {
        return Eur::decimal($this->net_cents);
    }

    public function setNetEurAttribute(mixed $value): void
    {
        $this->net_cents = Eur::parse($value, 'net_eur');
    }

    public function getGrossEurAttribute(): ?string
    {
        return Eur::decimal($this->gross_cents);
    }

    public function setGrossEurAttribute(mixed $value): void
    {
        $this->gross_cents = Eur::parse($value, 'gross_eur');
    }

    public function save(array $options = []): bool
    {
        if (! $this->writingWorkflow) {
            throw ValidationException::withMessages(['status' => __('Documents can only be changed through the controlled approval process.')]);
        }

        return parent::save($options);
    }

    private function persist(): void
    {
        $this->writingWorkflow = true;
        try {
            $this->save();
        } finally {
            $this->writingWorkflow = false;
        }
    }

    protected function validateDeletion(): void
    {
        throw ValidationException::withMessages(['status' => __('Documents and approvals are kept as a record. Please cancel instead.')]);
    }

    public function isEditable(): bool
    {
        return ! in_array($this->status, ['ordered', 'handed_over', 'completed', 'cancelled'], true);
    }

    public function isExpired(): bool
    {
        return $this->type === 'offer' && $this->valid_until !== null
            && CarbonImmutable::parse($this->valid_until, config('documents.timezone'))->endOfDay()->isPast();
    }

    public function deadline(): string
    {
        return $this->type === 'offer' ? $this->valid_until : ($this->discount_due_on ?? $this->payment_due_on);
    }

    /** @param array<string,mixed> $data */
    public static function open(User $actor, array $data, UploadedFile $original): self
    {
        Gate::forUser($actor)->authorize('create', self::class);
        self::validateOriginal($original);

        return DB::transaction(function () use ($actor, $data, $original): self {
            $record = new self(Arr::only($data, (new self)->getFillable()));
            $record->forceFill(['number' => 'DF-'.now()->format('y').'-'.Str::upper(Str::random(10)),
                'created_by_id' => $actor->id, 'created_by_name' => $actor->name]);
            $record->normalizeMetadata();
            $record->validateReferences($actor);
            $record->persist();
            $record->attachVersion($original, $actor);
            $record->persist();

            return $record->refresh();
        });
    }

    /** @param array<string,mixed> $data */
    public function revise(User $actor, array $data, ?UploadedFile $original, int $expectedRevision, bool $restart = false): self
    {
        if ($original !== null) {
            self::validateOriginal($original);
        }

        DB::transaction(function () use ($actor, $data, $original, $expectedRevision, $restart): void {
            $record = $this->locked($expectedRevision);
            Gate::forUser($actor->fresh())->authorize('update', $record);
            abort_unless(DocumentAccess::canReview($actor->fresh()) && $record->isEditable(), 403);
            $record->fill(Arr::only($data, $record->getFillable()));
            $record->normalizeMetadata();
            $record->validateReferences($actor);
            if (! $record->isDirty() && $original === null && ! $restart) {
                return;
            }
            $record->forceFill(['status' => 'draft', 'reviewer_id' => null, 'reviewer_name' => null,
                'reviewed_at' => null, 'approval_requested_at' => null, 'review_snapshot' => null,
                'approved_decision_id' => null, 'it_note' => null, 'revision' => $record->revision + 1]);
            $record->persist();
            if ($original !== null) {
                $record->attachVersion($original, $actor);
                $record->persist();
            }
            $record->audit('revision_created', 'New review required', $actor);
        });

        return $this->refresh();
    }

    private function normalizeMetadata(): void
    {
        app(InvoiceAccounting::class)->normalize($this);
        if ($this->type === 'offer') {
            $this->payment_due_on = null;
            $this->discount_due_on = null;
        } else {
            $this->valid_until = null;
        }
        if (blank($this->review_due_on) && filled($this->type === 'offer' ? $this->valid_until : $this->payment_due_on)) {
            $this->review_due_on = CarbonImmutable::parse($this->deadline())->subDays(2)->toDateString();
        }
        $this->invoice_key = $this->type !== 'offer' ? hash('sha256', json_encode([mb_strtolower(trim((string) $this->supplier_name)), mb_strtolower(trim((string) $this->reference)).($this->type === 'credit_note' ? ':credit' : '')], JSON_THROW_ON_ERROR)) : null;
        $duplicate = self::query()->where('invoice_key', $this->invoice_key);
        if ($this->exists) {
            $duplicate->whereKeyNot($this->id);
        }
        if ($this->type !== 'offer' && $duplicate->exists()) {
            throw ValidationException::withMessages(['reference' => __('A record already exists for this supplier and invoice number.')]);
        }
    }

    private function validateReferences(User $actor): void
    {
        app(InvoiceAccounting::class)->validate($this, $actor);
        foreach (['procurement_request_id' => ProcurementRequest::class, 'contract_id' => Contract::class,
            'external_service_provider_id' => ExternalServiceProvider::class, 'supplier_id' => Supplier::class, 'department_id' => Department::class] as $field => $model) {
            if ($this->{$field} !== null) {
                Gate::forUser($actor)->authorize('view', $model::findOrFail($this->{$field}));
            }
        }
        if ($this->approver_id !== null) {
            $approver = User::with('jobTitle')->find($this->approver_id);
            if ($approver === null || ! DocumentAccess::canCover($approver, (int) $this->net_cents, [$this->created_by_id])) {
                throw ValidationException::withMessages(['approver_id' => __('Please select another approver whose job title has a sufficient net limit.')]);
            }
        }
    }

    public static function validateOriginal(UploadedFile $file): void
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $allowed = ['pdf' => ['application/pdf'], 'png' => ['image/png'], 'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'], 'eml' => ['message/rfc822', 'text/plain'], 'xml' => ['application/xml', 'text/xml', 'text/plain']];
        Validator::make(['original' => $file, 'type_allowed' => isset($allowed[$extension]) && in_array($mime, $allowed[$extension], true)], [
            'original' => ['required', 'file', 'max:'.($extension === 'eml' ? 51200 : config('documents.max_file_kb'))],
            'type_allowed' => ['accepted'],
        ], ['type_allowed.accepted' => __('Please provide an original as PDF, PNG, JPEG, XML or EML.')])->validate();
    }

    private function attachVersion(UploadedFile $file, User $actor): void
    {
        $emailText = strtolower($file->getClientOriginalExtension()) === 'eml' ? app(InvoiceEmail::class)->parse($file->getRealPath()) : null;
        $hash = hash_file('sha256', $file->getRealPath());
        $media = $this->addMedia($file)->preservingOriginal()->usingFileName(Str::uuid().'.'.strtolower($file->getClientOriginalExtension()))
            ->usingName(mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 200))
            ->toMediaCollection('attachments', DomainAttachments::DISK);
        $version = $this->versions()->create(['media_id' => $media->id, 'number' => ($this->versions()->max('number') ?? 0) + 1,
            'sha256' => $hash, 'filename' => $media->name, 'mime_type' => $media->mime_type, 'size' => $media->size,
            'uploaded_by_id' => $actor->id, 'uploaded_by_name' => $actor->name, 'email_body_text' => $emailText]);
        $this->current_version_id = $version->id;
    }

    public function currentVersion(): DocumentVersion
    {
        return $this->versions()->with('media')->whereKey($this->current_version_id)->firstOrFail();
    }

    public function ensureOriginalIntact(): void
    {
        $version = $this->currentVersion();
        $media = $version->media;
        if ($media === null || $media->model_type !== self::class || (int) $media->model_id !== $this->id
            || ! hash_equals($version->sha256, hash_file('sha256', DomainAttachments::path($media)))) {
            throw ValidationException::withMessages(['original' => __('The original file no longer matches the stored document.')]);
        }
    }

    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        return [...$this->only(['number', 'title', 'type', 'supplier_name', 'reference', 'cost_center', 'net_cents', 'gross_cents',
            'currency', 'issued_on', 'valid_until', 'payment_due_on', 'discount_due_on', 'review_due_on',
            'approver_id', 'procurement_request_id', 'contract_id', 'external_service_provider_id']),
            ...(! empty($this->budget_allocations) || $this->service_on !== null || $this->source_currency !== 'EUR'
                ? $this->only(['budget_allocations', 'service_on', 'source_currency', 'source_net_cents', 'source_gross_cents', 'exchange_rate']) : []),
            ...($this->supplier_id === null ? [] : ['supplier_id' => $this->supplier_id]),
            ...($this->department_id === null ? [] : ['department_id' => $this->department_id]),
            'revision' => $this->revision, 'version_id' => $this->current_version_id,
            'sha256' => $this->currentVersion()->sha256, 'reviewer_id' => $this->reviewer_id,
            'reviewer_name' => $this->reviewer_name, 'reviewed_at' => $this->reviewed_at?->toIso8601String(), 'it_note' => $this->it_note];
    }

    public static function fingerprint(array $snapshot): string
    {
        ksort($snapshot);

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function submitForApproval(User $actor, ?string $note, int $expectedRevision): self
    {
        DB::transaction(function () use ($actor, $note, $expectedRevision): void {
            $record = $this->locked($expectedRevision);
            abort_unless(DocumentAccess::canReview($actor->fresh()) && in_array($record->status, ['draft', 'changes_requested', 'rejected'], true), 403);
            $record->ensureNotExpired();
            $record->ensureOriginalIntact();
            $record->validateReferences($actor);
            $approver = $record->approver()->with('jobTitle')->first();
            if ($approver === null || ! DocumentAccess::canCover($approver, $record->net_cents, [$record->created_by_id, $actor->id])) {
                throw ValidationException::withMessages(['approver_id' => __('The approval requires another person with a sufficient net limit.')]);
            }
            Validator::make(['it_note' => $note], ['it_note' => ['nullable', 'string', 'max:5000']])->validate();
            $record->forceFill(['status' => 'awaiting_approval', 'reviewer_id' => $actor->id, 'reviewer_name' => $actor->name,
                'reviewed_at' => now(), 'approval_requested_at' => now(), 'it_note' => $note, 'revision' => $record->revision + 1]);
            $record->review_snapshot = $record->snapshot();
            $record->persist();
            $record->audit('it_reviewed', 'IT review completed; approval requested', $actor);
            DocumentWorkflow::notify($record, $approver, 'requested');
        });

        return $this->refresh();
    }

    public function canDecide(User $actor): bool
    {
        return $this->status === 'awaiting_approval' && $this->approver_id === $actor->id
            && DocumentAccess::canCover($actor, $this->net_cents, [$this->created_by_id, $this->reviewer_id]) && ! $this->isExpired();
    }

    public function decide(User $actor, string $outcome, ?string $reason, int $expectedRevision): self
    {
        DB::transaction(function () use ($actor, $outcome, $reason, $expectedRevision): void {
            $record = $this->locked($expectedRevision);
            $actor = User::with('jobTitle')->lockForUpdate()->findOrFail($actor->id);
            $title = $actor->jobTitle()->lockForUpdate()->first();
            $actor->setRelation('jobTitle', $title);
            abort_unless($record->canDecide($actor), 403);
            Validator::make(['outcome' => $outcome, 'reason' => $reason], [
                'outcome' => ['required', Rule::in(['approved', 'rejected', 'changes_requested'])],
                'reason' => [$outcome === 'approved' ? 'nullable' : 'required', 'string', 'max:5000'],
            ], ['reason.required' => __('Please give a reason for the query or rejection.')])->validate();
            $record->ensureOriginalIntact();
            if (! hash_equals(self::fingerprint($record->review_snapshot ?? []), self::fingerprint($record->snapshot()))) {
                throw ValidationException::withMessages(['status' => __('The reviewed version has changed. Please repeat the IT review.')]);
            }
            $decision = $record->decisions()->create(['document_version_id' => $record->current_version_id,
                'revision' => $record->revision, 'actor_id' => $actor->id, 'actor_name' => $actor->name, 'outcome' => $outcome, 'reason' => $reason,
                'snapshot' => $record->snapshot(), 'fingerprint' => self::fingerprint($record->snapshot()),
                'authority' => ['job_title_id' => $title->id, 'job_title_name' => $title->name,
                    'job_title_revision' => $title->approval_revision, 'authority_revision' => $actor->approval_authority_revision,
                    'limit_cents' => $title->approval_limit_cents]]);
            $record->forceFill(['status' => $outcome, 'approved_decision_id' => $outcome === 'approved' ? $decision->id : null]);
            $record->persist();
            $record->audit('gf_decided', self::STATUSES[$outcome], $actor);
            DocumentWorkflow::notifyParticipants($record, $outcome, $actor->id);
        });

        return $this->refresh();
    }

    public function ensureApprovalValid(): void
    {
        $this->ensureNotExpired();
        $this->ensureOriginalIntact();
        $decision = $this->decisions()->whereKey($this->approved_decision_id)->first();
        $actor = $decision?->actor_id === null ? null : User::with('jobTitle')->lockForUpdate()->find($decision->actor_id);
        if ($actor !== null) {
            $actor->setRelation('jobTitle', $actor->jobTitle()->lockForUpdate()->first());
        }
        $authority = $decision?->authority ?? [];
        if ($decision === null || $decision->outcome !== 'approved' || $decision->revision !== $this->revision
            || ! hash_equals($decision->fingerprint, self::fingerprint($this->snapshot())) || $actor === null
            || ! DocumentAccess::canCover($actor, $this->net_cents, [$this->created_by_id, $this->reviewer_id])
            || self::fingerprint($authority) !== self::fingerprint(['job_title_id' => $actor->jobTitle->id, 'job_title_name' => $actor->jobTitle->name,
                'job_title_revision' => $actor->jobTitle->approval_revision, 'authority_revision' => $actor->approval_authority_revision,
                'limit_cents' => $actor->jobTitle->approval_limit_cents])) {
            throw ValidationException::withMessages(['status' => __('A current approval with a sufficient job title net limit is required.')]);
        }
    }

    public function fulfill(User $actor, string $reference, ?int $accountantId, int $expectedRevision): self
    {
        DB::transaction(function () use ($actor, $reference, $accountantId, $expectedRevision): void {
            $record = $this->locked($expectedRevision);
            abort_unless(DocumentAccess::canReview($actor->fresh()) && $record->status === 'approved', 403);
            $record->ensureApprovalValid();
            if ($record->type === 'offer' && $record->procurement_request_id !== null) {
                $request = $record->procurementRequest()->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('view', $request);
                $request->ensureHardwareApproved();
            }
            Validator::make(['fulfillment_reference' => trim($reference)], ['fulfillment_reference' => ['required', 'string', 'max:255']])->validate();
            $accountant = $accountantId === null ? null : User::find($accountantId);
            if ($record->type !== 'offer' && ($accountant === null || ! DocumentAccess::canAccount($accountant))) {
                throw ValidationException::withMessages(['accountant_id' => __('Please select an authorised person from accounting.')]);
            }
            $record->forceFill(['status' => $record->type === 'offer' ? 'ordered' : 'handed_over', 'fulfillment_reference' => trim($reference),
                'accountant_id' => $record->type !== 'offer' ? $accountant->id : null,
                'fulfilled_by_id' => $actor->id, 'fulfilled_at' => now()]);
            $record->persist();
            app(InvoiceAccounting::class)->post($record, $actor);
            $record->audit('fulfilled', self::STATUSES[$record->status], $actor);
            DocumentWorkflow::notifyParticipants($record, $record->status, $actor->id);
            if ($record->type !== 'offer') {
                DocumentWorkflow::notify($record, $accountant, 'handed_over');
            }
        });

        return $this->refresh();
    }

    public function complete(User $actor, int $expectedRevision): self
    {
        DB::transaction(function () use ($actor, $expectedRevision): void {
            $record = $this->locked($expectedRevision);
            abort_unless(in_array($record->status, ['ordered', 'handed_over'], true)
                && (DocumentAccess::canReview($actor->fresh()) || ($record->accountant_id === $actor->id && DocumentAccess::canAccount($actor->fresh()))), 403);
            $record->forceFill(['status' => 'completed', 'completed_at' => now()]);
            $record->persist();
            $record->audit('completed', 'Record completed', $actor);
            DocumentWorkflow::notifyParticipants($record, 'completed', $actor->id);
        });

        return $this->refresh();
    }

    public function cancel(User $actor, string $reason, int $expectedRevision): self
    {
        DB::transaction(function () use ($actor, $reason, $expectedRevision): void {
            $record = $this->locked($expectedRevision);
            abort_unless(DocumentAccess::canReview($actor->fresh()) && $record->isEditable(), 403);
            Validator::make(['reason' => trim($reason)], ['reason' => ['required', 'string', 'max:5000']])->validate();
            $record->forceFill(['status' => 'cancelled', 'invoice_key' => null]);
            $record->persist();
            $record->audit('cancelled', 'Cancelled: '.trim($reason), $actor);
            DocumentWorkflow::notifyParticipants($record, 'cancelled', $actor->id);
        });

        return $this->refresh();
    }

    public function addComment(User $actor, string $body): DocumentComment
    {
        return DB::transaction(function () use ($actor, $body): DocumentComment {
            $record = self::lockForUpdate()->findOrFail($this->id);
            Gate::forUser($actor->fresh())->authorize('view', $record);
            Validator::make(['body' => trim($body)], ['body' => ['required', 'string', 'max:5000']])->validate();
            $comment = $record->comments()->create(['author_id' => $actor->id, 'author_name' => $actor->name, 'body' => trim($body)]);
            $record->audit('comment_added', 'Comment added', $actor);
            DocumentWorkflow::notifyParticipants($record, 'comment', $actor->id);

            return $comment;
        });
    }

    public function expire(): void
    {
        DB::transaction(function (): void {
            $record = self::lockForUpdate()->findOrFail($this->id);
            if (! $record->isExpired() || ! in_array($record->status, ['draft', 'awaiting_approval', 'approved'], true)) {
                return;
            }
            $record->status = 'expired';
            $record->persist();
            $record->audit('expired', 'Quote expired', null);
            DocumentWorkflow::notifyParticipants($record, 'expired');
        });
        $this->refresh();
    }

    private function ensureNotExpired(): void
    {
        if ($this->isExpired()) {
            throw ValidationException::withMessages(['valid_until' => __('This quote has expired. Please obtain a valid quote and review again.')]);
        }
    }

    private function locked(int $expectedRevision): self
    {
        app(PermissionRegistrar::class)->clearPermissionsCollection();
        $record = self::lockForUpdate()->findOrFail($this->id);
        if ($record->revision !== $expectedRevision) {
            throw ValidationException::withMessages(['status' => __('The record has been changed in the meantime. Please reload.')]);
        }

        return $record;
    }

    private function audit(string $event, string $message, ?User $actor): void
    {
        activity('document_approvals')->performedOn($this)->causedBy($actor)->event($event === 'comment_added' ? $event : 'updated')
            ->withProperties(['workflow_event' => $event, 'revision' => $this->revision, 'version_id' => $this->current_version_id, 'status' => $this->status])->log($message);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return parent::getActivitylogOptions()->logOnly(['title', 'supplier_name', 'reference', 'status', 'revision', 'net_cents', 'gross_cents', 'department_id', 'approver_id', 'valid_until', 'review_due_on']);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk(DomainAttachments::DISK)->storeConversionsOnDisk(DomainAttachments::DISK);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(DocumentVersion::class);
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(DocumentDecision::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(DocumentComment::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function procurementRequest(): BelongsTo
    {
        return $this->belongsTo(ProcurementRequest::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ExternalServiceProvider::class, 'external_service_provider_id');
    }
}
