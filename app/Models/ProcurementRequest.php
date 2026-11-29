<?php

namespace App\Models;

use App\DomainAccess;
use App\Eur;
use App\Events\ProcurementStatusChanged;
use App\Notifications\ProcurementNotification;
use App\Policies\ProcurementRequestPolicy;
use App\ProcurementAccess;
use App\ProcurementApproval;
use App\ProcurementInventory;
use App\ProcurementStatus as S;
use App\SupportAccess;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

class ProcurementRequest extends OperationsRecord implements HasMedia
{
    use InteractsWithMedia;

    private bool $writingWorkflow = false;

    public function getActivitylogOptions(): LogOptions
    {
        return parent::getActivitylogOptions()->logOnly([...$this->getFillable(), 'status', 'revision', 'total_cents', 'budget_line_id', 'cost_center']);
    }

    protected $fillable = ['title', 'justification', 'priority', 'required_date', 'support_ticket_id', 'approver_id'];

    protected $attributes = ['status' => 'draft', 'revision' => 1, 'total_cents' => 0, 'priority' => 'normal', 'currency' => 'EUR', 'approval_policy_version' => 2, 'approval_revision' => 1];

    protected function casts(): array
    {
        return ['status' => S::class, 'revision' => 'integer', 'requester_id' => 'integer', 'created_by_id' => 'integer',
            'reviewer_id' => 'integer', 'support_ticket_id' => 'integer', 'support_approval_revision' => 'integer',
            'approver_id' => 'integer', 'approval_revision' => 'integer', 'approval_policy_version' => 'integer',
            'approval_decided_by' => 'integer', 'approval_decided_at' => 'datetime', 'approval_requested_at' => 'datetime', 'approval_job_title_id' => 'integer',
            'approval_job_title_revision' => 'integer', 'approval_authority_revision' => 'integer', 'approval_limit_cents' => 'integer',
            'budget_line_id' => 'integer', 'total_cents' => 'integer', 'approval_threshold_cents' => 'integer',
            'sap_orders' => 'array', 'required_date' => 'date:Y-m-d', 'submitted_at' => 'datetime', 'approved_at' => 'datetime',
            'completed_at' => 'datetime', 'sap_synced_at' => 'datetime', 'approval_reminded_at' => 'datetime'];
    }

    protected function validationRules(): array
    {
        return ['title' => ['required', 'string', 'max:255'], 'justification' => ['nullable', 'string', 'max:10000'],
            'priority' => ['required', Rule::in(array_keys(SupportTicket::PRIORITIES))], 'required_date' => ['nullable', 'date'],
            'requester_id' => ['required', 'exists:users,id'], 'created_by_id' => ['required', 'exists:users,id'],
            'total_cents' => ['required', 'integer', 'between:0,'.Eur::MAX_CENTS]];
    }

    public function save(array $options = []): bool
    {
        if (! $this->writingWorkflow) {
            throw ValidationException::withMessages(['status' => __('Procurements can only be changed through the controlled workflow.')]);
        }

        return parent::save($options);
    }

    protected function validateDeletion(): void
    {
        throw ValidationException::withMessages(['status' => __('Procurements are kept as a record. Please cancel instead.')]);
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

    /** @param array<string, mixed> $data @param array<int, array<string, mixed>> $items */
    public static function open(User $actor, array $data, array $items): self
    {
        Gate::forUser($actor)->authorize('create', self::class);

        return DB::transaction(function () use ($actor, $data, $items): self {
            $request = new self(Arr::only($data, (new self)->getFillable()));
            $request->forceFill(['number' => 'BA-'.now()->format('y').'-'.Str::upper(Str::random(14)), 'requester_id' => $actor->id, 'created_by_id' => $actor->id]);
            $request->persist();
            $request->replaceItems($actor, $items);
            $request->synchronizeOrderApproval();
            $request->persist();
            $request->notifyOrderApprover();

            return $request->refresh();
        }, 3);
    }

    /** @param array<string, mixed> $data @param array<int, array<string, mixed>> $items */
    public function revise(User $actor, array $data, array $items, int $expectedRevision): self
    {
        return DB::transaction(function () use ($actor, $data, $items, $expectedRevision): self {
            $current = $this->locked($expectedRevision);
            Gate::forUser($actor->fresh())->authorize('update', $current);
            abort_unless((new ProcurementRequestPolicy)->update($actor->fresh(), $current), 403);
            $current->fill(Arr::only($data, $current->getFillable()));
            $current->approval_policy_version = 2;
            $current->approval_revision++;
            $current->replaceItems($actor, $items);
            $current->synchronizeOrderApproval();
            $current->revision++;
            $current->persist();
            $current->recordApprovalEvent(__('Requirement changed – new approval required'), $actor);
            $current->notifyOrderApprover();

            return $this->refresh();
        }, 3);
    }

    /** @param array<int, array<string, mixed>> $items */
    private function replaceItems(User $actor, array $items): void
    {
        $actor = $actor->fresh();
        abort_unless($actor instanceof User, 403);
        Validator::make(['items' => $items], ['items' => ['required', 'array', 'min:1', 'max:100'], 'items.*' => ['array']])->validate();
        $storedItems = $this->items()->lockForUpdate()->get()->keyBy('id');
        $claimedIds = [];
        $rows = [];
        $total = 0;
        foreach (array_values($items) as $index => $data) {
            $previous = null;
            if (filled($data['id'] ?? null)) {
                Validator::make($data, ['id' => ['integer', 'min:1']])->validate();
                $previous = $storedItems->get((int) $data['id']);
                if ($previous === null || in_array($previous->id, $claimedIds, true)) {
                    throw ValidationException::withMessages(['items' => __('Please use only existing items of this request, each only once.')]);
                }
                $claimedIds[] = $previous->id;
            }
            $budgetLineId = $this->itemBudgetReference($actor, $data, $previous, $index);
            $supplierId = $this->itemSupplierReference($actor, $data, $previous, $index);
            $data = Arr::only($data, ['category', 'description', 'quantity', 'unit_price_eur', 'unit', 'vendor_name', 'offer_reference', 'product_url', 'term_months', 'assigned_user_id']);
            $data = Validator::make($data, [
                'category' => ['required', Rule::in(array_keys(ProcurementRequestItem::CATEGORIES))], 'description' => ['required', 'string', 'max:255'],
                'quantity' => ['required'], 'unit_price_eur' => ['required'], 'unit' => ['nullable', 'string', 'max:40'],
                'vendor_name' => ['nullable', 'string', 'max:255'], 'offer_reference' => ['nullable', 'string', 'max:255'],
                'product_url' => ['nullable', 'url:http,https', 'max:2000'], 'term_months' => ['nullable', 'integer', 'between:1,120'],
                'assigned_user_id' => ['nullable', 'integer', 'exists:users,id'],
            ])->validate();
            $data['unit'] = filled($data['unit'] ?? null) ? $data['unit'] : __('pcs');
            $quantity = Eur::parse($data['quantity'], 'items.'.$index.'.quantity');
            $price = Eur::parse($data['unit_price_eur'], 'items.'.$index.'.unit_price_eur');
            if ($quantity < 1 || $quantity > 100000 || (in_array($data['category'], ['hardware', 'accessory'], true) && $quantity % 100 !== 0)) {
                throw ValidationException::withMessages(['items' => __('Quantities must be between 0.01 and 1,000; hardware and accessories require whole numbers.')]);
            }
            $total += intdiv($quantity * $price + 50, 100);
            $rows[] = Arr::except($data, ['quantity', 'unit_price_eur']) + ['procurement_request_id' => $this->id, 'position' => $index + 1, 'budget_line_id' => $budgetLineId, 'supplier_id' => $supplierId,
                'quantity_hundredths' => $quantity, 'unit_price_cents' => $price, 'created_at' => now(), 'updated_at' => now()];
        }
        Validator::make(['total_cents' => $total], ['total_cents' => ['integer', 'between:0,'.Eur::MAX_CENTS]])->validate();
        $this->items()->delete();
        foreach ($rows as $row) {
            DB::table('procurement_request_items')->insert($row);
        }
        $this->total_cents = $total;
        $this->unsetRelation('items');
    }

    /** @param array<string, mixed> $data */
    private function itemBudgetReference(User $actor, array $data, ?ProcurementRequestItem $previous, int $index): ?int
    {
        $reference = array_key_exists('budget_line_id', $data) ? $data['budget_line_id'] : $previous?->budget_line_id;
        $reference = blank($reference) ? null : $reference;
        $field = 'items.'.$index.'.budget_line_id';
        Validator::make(['items' => [$index => ['budget_line_id' => $reference]]], [$field => ['nullable', 'integer', 'min:1']])->validate();
        $reference = $reference === null ? null : (int) $reference;
        $canRead = DomainAccess::canRead(BudgetLine::class, $actor);
        abort_if(! $canRead && $reference !== $previous?->budget_line_id, 403);
        if ($reference === null) {
            return null;
        }
        $line = BudgetLine::query()->lockForUpdate()->find($reference);
        if ($line === null) {
            throw ValidationException::withMessages([$field => __('Please select an existing budget line.')]);
        }
        if ($canRead) {
            Gate::forUser($actor)->authorize('view', $line);
        }

        return $line->id;
    }

    /** @param array<string, mixed> $data */
    private function itemSupplierReference(User $actor, array $data, ?ProcurementRequestItem $previous, int $index): ?int
    {
        $reference = array_key_exists('supplier_id', $data) ? $data['supplier_id'] : $previous?->supplier_id;
        $reference = blank($reference) ? null : $reference;
        $field = 'items.'.$index.'.supplier_id';
        Validator::make(['items' => [$index => ['supplier_id' => $reference]]], [$field => ['nullable', 'integer', 'min:1']])->validate();
        $reference = $reference === null ? null : (int) $reference;
        $canRead = DomainAccess::canRead(Supplier::class, $actor);
        abort_if(! $canRead && $reference !== $previous?->supplier_id, 403);
        if ($reference === null) {
            return null;
        }
        $supplier = Supplier::query()->lockForUpdate()->find($reference);
        if ($supplier === null) {
            throw ValidationException::withMessages([$field => __('Please select an existing supplier.')]);
        }
        if ($canRead) {
            Gate::forUser($actor)->authorize('view', $supplier);
        }

        return $supplier->id;
    }

    public function hasHardware(): bool
    {
        return $this->items()->whereIn('category', ['hardware', 'accessory'])->exists();
    }

    private function synchronizeOrderApproval(): void
    {
        Validator::make($this->getAttributes(), [
            'support_ticket_id' => ['nullable', 'integer', 'exists:support_tickets,id'],
            'approver_id' => ['nullable', 'integer', 'exists:users,id'],
        ])->validate();
        if ($this->support_ticket_id !== null && $this->approver_id !== null) {
            throw ValidationException::withMessages(['approver_id' => __('Please select either a hardware ticket or a direct approver.')]);
        }
        $this->forceFill(['approval_status' => $this->approver_id === null ? null : 'pending',
            'approval_decided_by' => null, 'approval_decided_by_name' => null, 'approval_decided_at' => null,
            'approval_reason' => null, 'approval_requested_at' => $this->approver_id === null ? null : now(), 'approval_reminded_at' => null, 'approval_job_title_id' => null, 'approval_job_title_name' => null, 'approval_job_title_revision' => null,
            'approval_authority_revision' => null, 'approval_limit_cents' => null, 'approval_fingerprint' => null,
            'support_approval_revision' => null, 'approved_at' => null]);
        if ($this->support_ticket_id === null) {
            if ($this->approver_id !== null) {
                ProcurementApproval::snapshot(User::findOrFail($this->approver_id), $this->total_cents, [$this->requester_id, $this->created_by_id]);
            }

            return;
        }
        User::whereKey($this->requester_id)->lockForUpdate()->firstOrFail();
        $ticket = SupportTicket::whereKey($this->support_ticket_id)->lockForUpdate()->firstOrFail();
        if ($ticket->category !== 'hardware' || $ticket->requester_id !== $this->requester_id || in_array($ticket->status, ['closed', 'resolved'], true)) {
            throw ValidationException::withMessages(['support_ticket_id' => __('Please select one of your own open hardware requests.')]);
        }
        $fingerprint = $this->hardwareFingerprint();
        if ($ticket->procurement_fingerprint !== $fingerprint) {
            $ticket->procurement_fingerprint = $fingerprint;
            $ticket->save();
        }
        $this->support_approval_revision = $ticket->approval_revision;
    }

    private function hardwareFingerprint(): string
    {
        return hash('sha256', json_encode([$this->id, $this->requester_id, $this->created_by_id, $this->currency, $this->total_cents, $this->approval_revision, trim((string) $this->title), trim((string) $this->justification), $this->required_date?->toDateString(),
            $this->items()->get()->map(fn (ProcurementRequestItem $item): array => $item->only(['category', 'description', 'quantity_hundredths', 'unit', 'unit_price_cents', 'vendor_name', 'offer_reference', 'product_url', 'term_months', 'assigned_user_id'])
                + ($item->budget_line_id === null ? [] : ['budget_line_id' => $item->budget_line_id])
                + ($item->supplier_id === null ? [] : ['supplier_id' => $item->supplier_id]))->all()], JSON_THROW_ON_ERROR));
    }

    public function ensureHardwareApproved(): void
    {
        app(PermissionRegistrar::class)->clearPermissionsCollection();
        if ($this->support_ticket_id === null) {
            $approver = User::whereKey($this->approver_id)->lockForUpdate()->first();
            if ($approver !== null) {
                $approver->setRelation('jobTitle', JobTitle::whereKey($approver->job_title_id)->lockForUpdate()->first());
            }
            if ($approver === null || $this->approval_status !== 'approved'
                || $this->approval_decided_by !== $approver->id || $this->approval_fingerprint !== $this->hardwareFingerprint()
                || ! ProcurementApproval::matches($this, $approver, $this->total_cents, [$this->requester_id, $this->created_by_id])) {
                throw ValidationException::withMessages(['approver_id' => __('The current order requires a valid approval with a sufficient job title net limit. Please request the approval again.')]);
            }

            return;
        }
        $requester = User::whereKey($this->requester_id)->lockForUpdate()->firstOrFail();
        $ticket = SupportTicket::whereKey($this->support_ticket_id)->lockForUpdate()->first();
        $approver = User::whereKey($requester->support_approver_id)->lockForUpdate()->first();
        if ($approver !== null) {
            $approver->setRelation('jobTitle', JobTitle::whereKey($approver->job_title_id)->lockForUpdate()->first());
        }
        if ($ticket === null || $this->approver_id !== null || $ticket->requester_id !== $this->requester_id || $ticket->category !== 'hardware'
            || $ticket->approval_status !== 'approved' || $ticket->procurement_fingerprint !== $this->hardwareFingerprint()
            || $ticket->approval_decided_by !== $requester->support_approver_id || $approver === null
            || ! SupportAccess::canReviewApproval($approver, $ticket)
            || ! ProcurementApproval::matches($ticket, $approver, $this->total_cents, [$this->requester_id, $this->created_by_id])
            || $ticket->status === 'closed') {
            throw ValidationException::withMessages(['support_ticket_id' => __('The current hardware ticket requires a new manager approval with a sufficient job title net limit.')]);
        }
        $this->support_approval_revision = $ticket->approval_revision;
    }

    public function canDecideOrderApproval(User $actor): bool
    {
        return $this->support_ticket_id === null && $this->approver_id === $actor->id
            && $this->approval_status === 'pending' && ($this->status->isEditable() || in_array($this->status, [S::Approved, S::SapError], true))
            && ProcurementApproval::canCover($actor, $this->total_cents, [$this->requester_id, $this->created_by_id]);
    }

    public function decideOrderApproval(User $by, bool $approved, ?string $reason, int $expectedRevision): self
    {
        DB::transaction(function () use ($by, $approved, $reason, $expectedRevision): void {
            $current = $this->locked($expectedRevision);
            app(PermissionRegistrar::class)->clearPermissionsCollection();
            $actor = $by->fresh();
            abort_unless($actor instanceof User && $current->canDecideOrderApproval($actor), 403);
            Validator::make(['reason' => $reason], ['reason' => [$approved ? 'nullable' : 'required', 'string', 'max:2000']],
                ['reason.required' => __('Please give a reason for the rejection.')])->validate();
            $snapshot = ProcurementApproval::snapshot($actor, $current->total_cents, [$current->requester_id, $current->created_by_id]);
            $current->forceFill($snapshot + ['approval_status' => $approved ? 'approved' : 'rejected',
                'approval_decided_by' => $actor->id, 'approval_decided_by_name' => $actor->name, 'approval_decided_at' => now(),
                'approval_reason' => $reason, 'approval_fingerprint' => $current->hardwareFingerprint()]);
            $current->revision++;
            $current->persist();
            $current->recordApprovalEvent($approved ? __('Order approval granted') : __('Order approval rejected'), $actor);
            $requester = $current->requester;
            $requester->notify(new ProcurementNotification($current->id, $current->revision, $current->number, $current->title,
                $approved ? 'Order approval granted' : 'Order approval rejected'));
        }, 3);

        return $this->refresh();
    }

    /** @param array{approver_id?:int|null, support_ticket_id?:int|null} $data */
    public function requestOrderApproval(User $actor, array $data, int $expectedRevision): self
    {
        DB::transaction(function () use ($actor, $data, $expectedRevision): void {
            $current = $this->locked($expectedRevision);
            app(PermissionRegistrar::class)->clearPermissionsCollection();
            abort_unless((new ProcurementRequestPolicy)->requestApproval($actor->fresh(), $current), 403);
            $from = $current->status;
            $technicalApprovalAt = $current->approved_at;
            $current->fill(['approver_id' => $data['approver_id'] ?? null, 'support_ticket_id' => $data['support_ticket_id'] ?? null]);
            if ($current->approver_id === null && $current->support_ticket_id === null) {
                throw ValidationException::withMessages(['approver_id' => __('Please select an approver or a hardware ticket.')]);
            }
            $current->approval_policy_version = 2;
            $current->approval_revision++;
            $current->synchronizeOrderApproval();
            if (in_array($from, [S::Approved, S::SapError], true)) {
                $current->approved_at = $technicalApprovalAt;
            } elseif (! $current->status->isEditable()) {
                $current->status = S::ChangesRequested;
            }
            $current->revision++;
            $current->persist();
            $current->recordApprovalEvent(__('Order approval requested again'), $actor, $from);
            $current->notifyOrderApprover();
        }, 3);

        return $this->refresh();
    }

    public function approvalLabel(): string
    {
        if ($this->support_ticket_id !== null) {
            return $this->supportTicket?->approvalLabel() ?? __('Approval required');
        }
        if ($this->approval_status === 'approved') {
            $approver = $this->approver;
            if ($approver === null || ! ProcurementApproval::matches($this, $approver, $this->total_cents, [$this->requester_id, $this->created_by_id])) {
                return __('Approval required again');
            }
        }

        return match ($this->approval_status) {
            'approved' => __('Approved'), 'rejected' => __('Rejected'), 'pending' => __('Pending'), default => __('Approval required'),
        };
    }

    public function notifyOrderApprover(): void
    {
        $approver = $this->approver()->first();
        if ($approver !== null && $this->canDecideOrderApproval($approver)) {
            $approver->notify(new ProcurementNotification($this->id, $this->revision, $this->number, $this->title, 'Order approval requested', 'approver'));
        }
    }

    private function recordApprovalEvent(string $comment, User $actor, ?S $from = null): void
    {
        DB::table('procurement_status_logs')->insert(['procurement_request_id' => $this->id,
            'from_status' => ($from ?? $this->status)->value, 'to_status' => $this->status->value,
            'user_id' => $actor->id, 'actor_name' => $actor->name, 'comment' => $comment,
            'meta' => json_encode($this->only(['total_cents', 'revision', 'approval_revision', 'approval_policy_version',
                'approver_id', 'support_ticket_id', 'support_approval_revision', 'approval_status', 'approval_decided_by',
                'approval_decided_by_name', 'approval_decided_at', 'approval_reason', 'approval_job_title_id', 'approval_job_title_name',
                'approval_job_title_revision', 'approval_authority_revision', 'approval_limit_cents', 'approval_fingerprint'])
                + ['items' => $this->items()->get()->map(fn (ProcurementRequestItem $item): array => $item->only(['category', 'description', 'quantity_hundredths', 'unit_price_cents', 'budget_line_id', 'supplier_id']))->all()], JSON_THROW_ON_ERROR),
            'created_at' => now()]);
    }

    private function locked(int $expectedRevision): self
    {
        $current = self::lockForUpdate()->findOrFail($this->id);
        if ($current->revision !== $expectedRevision) {
            throw ValidationException::withMessages(['status' => __('The request has been changed in the meantime. Please reload and check again.')]);
        }

        return $current;
    }

    public function requiresManagementApproval(): bool
    {
        return $this->approval_policy_version === 1 && $this->total_cents > ($this->approval_threshold_cents ?? Eur::parse(config('procurement.gf_threshold_eur')));
    }

    public function transitionTo(S $to, User $by, ?string $comment = null, ?int $expectedRevision = null): self
    {
        DB::transaction(function () use ($to, $by, $comment, $expectedRevision): void {
            $current = $this->locked($expectedRevision ?? $this->revision);
            app(PermissionRegistrar::class)->clearPermissionsCollection();
            $actor = $by->fresh();
            Gate::forUser($actor)->authorize('transition', [$current, $to]);
            abort_unless((new ProcurementRequestPolicy)->transition($actor, $current, $to), 403);
            Validator::make(['comment' => $comment], ['comment' => [in_array($to, [S::Rejected, S::ChangesRequested, S::Cancelled], true) ? 'required' : 'nullable', 'string', 'max:2000']])->validate();
            if (in_array($to, [S::Submitted, S::InReview, S::PendingApproval, S::Approved], true)) {
                $current->ensureHardwareApproved();
            }
            if ($to === S::Submitted) {
                if (! $current->items()->exists() || $current->total_cents < 1) {
                    throw ValidationException::withMessages(['items' => __('Please enter at least one item with a positive total amount.')]);
                }
                $current->submitted_at = now();
                $current->approval_threshold_cents = $current->approval_policy_version === 1 ? Eur::parse(config('procurement.gf_threshold_eur')) : null;
            }
            if ($to === S::InReview) {
                $current->reviewer_id = $actor->id;
            }
            if (in_array($to, [S::PendingApproval, S::Approved], true)) {
                if ($current->budget_line_id === null || blank($current->cost_center)) {
                    throw ValidationException::withMessages(['budget_line_id' => __('Budget line and cost center are required before IT approval.')]);
                }
                $budget = $current->budgetLine()->lockForUpdate()->firstOrFail();
                if ($current->status === S::InReview) {
                    Gate::forUser($actor)->authorize('view', $budget);
                }
                if ($current->status === S::InReview && (($to === S::Approved) === $current->requiresManagementApproval())) {
                    throw ValidationException::withMessages(['status' => __('Above the cost threshold, management approval is also required.')]);
                }
                if ($to === S::Approved) {
                    $current->approved_at = now();
                }
            }
            if ($to === S::ChangesRequested) {
                $current->approved_at = null;
                $current->approval_threshold_cents = null;
            }
            if ($to === S::Completed) {
                ProcurementInventory::ensureComplete($current, $actor);
                $current->completed_at = now();
            }
            $current->changeStatus($to, $actor, $comment);
        }, 3);

        return $this->refresh();
    }

    /** @param array<string, mixed> $data @param array<int, array<string, mixed>> $mappings */
    public function account(User $actor, array $data, array $mappings, int $expectedRevision): self
    {
        DB::transaction(function () use ($actor, $data, $mappings, $expectedRevision): void {
            $current = $this->locked($expectedRevision);
            abort_unless(ProcurementAccess::canReview($actor->fresh()) && $current->status === S::InReview, 403);
            $current->ensureHardwareApproved();
            $valid = Validator::make($data, ['budget_line_id' => ['required', 'integer', 'exists:budget_lines,id'], 'cost_center' => ['required', 'string', 'max:80']])->validate();
            Gate::forUser($actor)->authorize('view', BudgetLine::findOrFail($valid['budget_line_id']));
            $current->forceFill($valid);
            foreach ($mappings as $mapping) {
                $item = $current->items()->findOrFail($mapping['id'] ?? null);
                $values = Validator::make($mapping, ['sap_item_code' => ['nullable', 'string', 'max:80'], 'sap_gl_account' => ['nullable', 'string', 'max:80'], 'sap_vendor_code' => ['nullable', 'string', 'max:80']])->validate();
                DB::table('procurement_request_items')->where('id', $item->id)->update($values);
            }
            $current->revision++;
            $current->persist();
        }, 3);

        return $this->refresh();
    }

    private function changeStatus(S $to, ?User $actor, ?string $comment = null): void
    {
        $from = $this->status;
        if (! $from->canTransitionTo($to)) {
            throw ValidationException::withMessages(['status' => __('This status change is not allowed.')]);
        }
        $this->status = $to;
        $this->revision++;
        $this->approval_reminded_at = null;
        $this->persist();
        DB::table('procurement_status_logs')->insert(['procurement_request_id' => $this->id, 'from_status' => $from->value, 'to_status' => $to->value,
            'user_id' => $actor?->id, 'actor_name' => $actor?->name, 'comment' => $comment,
            'meta' => json_encode([...$this->only(['approval_policy_version', 'approver_id', 'approval_revision', 'approval_decided_by', 'approval_job_title_id', 'approval_job_title_name', 'approval_job_title_revision', 'approval_authority_revision', 'approval_limit_cents']), 'total_cents' => $this->total_cents, 'revision' => $this->revision, 'threshold_cents' => $this->approval_threshold_cents, 'support_approval_revision' => $this->support_approval_revision, 'budget_line_id' => $this->budget_line_id, 'cost_center' => $this->cost_center, 'items' => $this->items()->get()->map(fn (ProcurementRequestItem $item): array => $item->only(['category', 'description', 'quantity_hundredths', 'unit_price_cents', 'sap_item_code', 'sap_gl_account', 'sap_vendor_code', 'budget_line_id', 'supplier_id']))->all()], JSON_THROW_ON_ERROR), 'created_at' => now()]);
        event(new ProcurementStatusChanged($this->id, $from, $to, $actor?->id, $this->revision));
    }

    /** @param array{DocEntry:int,DocNum:int} $document */
    public function recordSapSubmission(array $document): void
    {
        if (! in_array($this->status, [S::Approved, S::SapError], true)) {
            return;
        }
        $this->ensureHardwareApproved();
        $this->forceFill(['sap_request_doc_entry' => $document['DocEntry'], 'sap_request_doc_num' => $document['DocNum'], 'sap_last_error' => null, 'sap_synced_at' => now()]);
        foreach ($this->items()->get()->values() as $index => $item) {
            DB::table('procurement_request_items')->where('id', $item->id)->update(['sap_line_num' => $index]);
        }
        $this->changeStatus(S::SentToSap, null, __('SAP purchase request :number created', ['number' => $document['DocNum']]));
    }

    public function recordSapError(): void
    {
        $this->sap_last_error = __('SAP processing failed. Check the configuration and the SAP log, then try again.');
        if ($this->status === S::Approved) {
            $this->changeStatus(S::SapError, null, $this->sap_last_error);
        } else {
            $this->persist();
        }
    }

    /** @param array{cancelled:bool,orders:array<int,array{DocEntry:int,DocNum:int}>,received:array<int,int>} $state */
    public function recordSapState(array $state): void
    {
        if (! in_array($this->status, [S::SentToSap, S::Ordered, S::PartiallyReceived, S::Received], true)) {
            return;
        }
        $this->revision++;
        $this->sap_synced_at = now();
        $this->sap_last_error = null;
        $this->sap_orders = $state['orders'];
        if ($this->status === S::SentToSap && $state['orders'] === [] && $state['cancelled']) {
            $this->changeStatus(S::Cancelled, null, __('Purchase request cancelled in SAP'));

            return;
        }
        if ($this->status === S::SentToSap && $state['orders'] !== []) {
            $this->changeStatus(S::Ordered, null, __('SAP order found'));
        }
        foreach ($this->items()->get() as $item) {
            $received = min($item->quantity_hundredths, max(0, $state['received'][$item->sap_line_num] ?? 0));
            DB::table('procurement_request_items')->where('id', $item->id)->update(['received_hundredths' => $received]);
        }
        $items = $this->items()->get();
        if ($items->isNotEmpty() && $items->every(fn (ProcurementRequestItem $item): bool => $item->received_hundredths >= $item->quantity_hundredths)) {
            if (in_array($this->status, [S::Ordered, S::PartiallyReceived], true)) {
                ProcurementInventory::create($this);
                $this->changeStatus(S::Received, null, __('Full goods receipt posted in SAP'));
            }
        } elseif ($this->status === S::Received) {
            $this->changeStatus(S::PartiallyReceived, null, __('Goods receipt no longer complete due to a return or SAP correction; please check the inventory.'));
        } elseif ($this->status === S::Ordered && $items->sum('received_hundredths') > 0) {
            $this->changeStatus(S::PartiallyReceived, null, __('Partial goods receipt posted in SAP'));
        }
        $this->persist();
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProcurementRequestItem::class)->orderBy('position');
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(ProcurementStatusLog::class)->latest('id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function supportTicket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class);
    }

    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'procurement_request_task')->withTimestamps();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('domain-attachments')->storeConversionsOnDisk('domain-attachments')->acceptsMimeTypes(['application/pdf', 'image/png', 'image/jpeg']);
    }
}
