<?php

namespace App\Models;

use App\Eur;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class BudgetExpense extends OperationsRecord implements HasMedia
{
    use InteractsWithMedia;

    protected $fillable = ['budget_line_id', 'name', 'spent_on', 'amount_cents', 'amount_eur', 'reference', 'note', 'status', 'due_on', 'paid_on', 'kind'];

    protected $attributes = ['status' => 'confirmed', 'kind' => 'expense'];

    public const array STATUSES = ['expected' => 'Expected', 'confirmed' => 'Confirmed', 'cancelled' => 'Cancelled'];

    protected $appends = ['amount_eur'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }

    protected function validationRules(): array
    {
        return ['budget_line_id' => ['required', 'integer', 'exists:budget_lines,id'], 'name' => ['required', 'string', 'max:255'],
            'spent_on' => ['required', 'date_format:Y-m-d'], 'amount_cents' => ['required', 'integer', 'min:1', 'max:'.Eur::MAX_CENTS],
            'reference' => ['nullable', 'string', 'max:255'], 'note' => ['nullable', 'string', 'max:10000'],
            'kind' => ['required', Rule::in(['expense', 'credit'])], 'status' => ['required', Rule::in(array_keys(self::STATUSES))], 'due_on' => ['nullable', 'date_format:Y-m-d'], 'paid_on' => ['nullable', 'date_format:Y-m-d']];
    }

    protected function validateRelationships(): void
    {
        if ($this->exists && self::whereKey($this->id)->value('document_approval_id') !== null
            && $this->isDirty(['budget_line_id', 'spent_on', 'amount_cents', 'kind', 'status', 'contract_charge_id', 'document_approval_id', 'document_allocation_key'])) {
            throw ValidationException::withMessages(['amount_eur' => __('Booked invoice amounts cannot be changed. Corrections are made with a credit note.')]);
        }
        if ($this->kind === 'credit' && $this->contract_charge_id !== null) {
            throw ValidationException::withMessages(['kind' => __('Credit notes are booked separately and do not replace a contract period.')]);
        }
        $line = $this->line()->lockForUpdate()->firstOrFail();
        $budget = $line->budget()->lockForUpdate()->firstOrFail();
        $this->authorizeReference($line, 'budget_line_id');
        if ((int) substr($this->spent_on, 0, 4) !== $budget->year) {
            throw ValidationException::withMessages(['spent_on' => __('The expense date must be within the budget\'s financial year.')]);
        }
        if ($this->contract_charge_id !== null) {
            $charge = $this->charge()->firstOrFail();
            if ($this->budget_line_id !== $charge->budget_line_id || $this->spent_on !== $charge->period_start) {
                throw ValidationException::withMessages(['spent_on' => __('Budget line and service date must match the contract period.')]);
            }
        }
        if ($this->paid_on !== null && $this->status !== 'confirmed') {
            throw ValidationException::withMessages(['paid_on' => __('Only confirmed expenses can be marked as paid.')]);
        }
        if ((! $this->exists || $this->isDirty('status')) && $this->status === 'confirmed') {
            $this->confirmed_at = now();
            $this->confirmed_by_id = auth()->id();
        }
    }

    protected function validateDeletion(): void
    {
        if ($this->contract_charge_id !== null || $this->document_approval_id !== null) {
            throw ValidationException::withMessages(['status' => __('Linked expenses are kept as a record. Please cancel them instead.')]);
        }
    }

    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('budget_expenses.status', 'confirmed');
    }

    public function charge(): BelongsTo
    {
        return $this->belongsTo(ContractCharge::class, 'contract_charge_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocumentApproval::class, 'document_approval_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class, 'budget_line_id');
    }

    public function getAmountEurAttribute(): ?string
    {
        return Eur::decimal($this->amount_cents);
    }

    public function setAmountEurAttribute(mixed $value): void
    {
        $this->amount_cents = Eur::parse($value, 'amount_eur');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('domain-attachments')
            ->storeConversionsOnDisk('domain-attachments')
            ->acceptsMimeTypes(['application/pdf', 'image/png', 'image/jpeg']);
    }
}
