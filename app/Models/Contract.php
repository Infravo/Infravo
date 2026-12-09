<?php

namespace App\Models;

use App\ContractBilling;
use App\Eur;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Contract extends OperationsRecord implements HasMedia
{
    use InteractsWithMedia;

    protected $fillable = ['supplier_id', 'contract_number', 'name', 'provider', 'type', 'status', 'starts_on', 'minimum_term_ends_on', 'ends_on', 'notice_months', 'renewal_months', 'billing_interval', 'amount_cents', 'amount_eur', 'asset_id', 'note', 'automatic_expenses', 'billing_anchor_on', 'payment_timing', 'payment_offset_days'];

    protected $attributes = ['type' => 'subscription', 'status' => 'active', 'notice_months' => 0, 'renewal_months' => 0, 'billing_interval' => 'monthly', 'amount_cents' => 0, 'automatic_expenses' => false, 'payment_timing' => 'advance', 'payment_offset_days' => 0];

    protected $appends = ['amount_eur'];

    public const array TYPES = ['mobile' => 'Mobile', 'subscription' => 'Subscription', 'license' => 'Software license', 'hardware_license' => 'Hardware license', 'support' => 'Support / Maintenance', 'other' => 'Other'];

    public const array STATUSES = ['draft' => 'Draft', 'active' => 'Active', 'cancelled' => 'Terminated', 'ended' => 'Ended'];

    public const array INTERVALS = ['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'yearly' => 'Annually', 'once' => 'One-time'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'notice_months' => 'integer', 'renewal_months' => 'integer', 'automatic_expenses' => 'boolean', 'payment_offset_days' => 'integer'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    protected function validationRules(): array
    {
        return ['supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'contract_number' => ['required', 'string', 'max:120', Rule::unique('contracts')->ignore($this->id)],
            'name' => ['required', 'string', 'max:255'], 'provider' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(array_keys(self::TYPES))], 'status' => ['required', Rule::in(array_keys(self::STATUSES))],
            'starts_on' => ['required', 'date_format:Y-m-d'], 'minimum_term_ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'], 'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'notice_months' => ['required', 'integer', 'min:0', 'max:60'], 'renewal_months' => ['required', 'integer', 'min:0', 'max:120'],
            'billing_interval' => ['required', Rule::in(array_keys(self::INTERVALS))],
            'amount_cents' => ['required', 'integer', 'min:0', 'max:'.Eur::MAX_CENTS], 'asset_id' => ['nullable', 'integer', 'exists:assets,id'],
            'note' => ['nullable', 'string', 'max:10000'],
            'automatic_expenses' => ['required', 'boolean'],
            'billing_anchor_on' => ['required_if:automatic_expenses,1', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'payment_timing' => ['required', Rule::in(['advance', 'arrears'])],
            'payment_offset_days' => ['required', 'integer', 'between:0,365'],
        ];
    }

    protected function validateRelationships(): void
    {
        $this->authorizeReference($this->supplier()->lockForUpdate()->first(), 'supplier_id');
        if ($this->automatic_expenses && $this->isDirty('automatic_expenses') && auth()->user() !== null) {
            Gate::authorize('create', BudgetExpense::class);
        }
        $this->attributes['notice_due_on'] = $this->notice_due_on;
        $this->authorizeReference($this->asset()->lockForUpdate()->first(), 'asset_id');
        if ($this->ends_on === null && $this->renewal_months > 0) {
            throw ValidationException::withMessages(['renewal_months' => __('A renewal requires a fixed end of term.')]);
        }
        if ($this->minimum_term_ends_on !== null && $this->ends_on !== null && $this->minimum_term_ends_on > $this->ends_on) {
            throw ValidationException::withMessages(['minimum_term_ends_on' => __('The minimum term cannot end after the contract.')]);
        }
        if (in_array($this->status, ['cancelled', 'ended'], true) && $this->ends_on === null) {
            throw ValidationException::withMessages(['ends_on' => __('Please enter the end date for terminated or ended contracts.')]);
        }
        if ($this->exists && $this->isDirty('amount_cents') && $this->charges()->exists()) {
            throw ValidationException::withMessages(['amount_eur' => __('Please create a new price version. Periods already generated stay traceable.')]);
        }
    }

    public function procurementItem(): BelongsTo
    {
        return $this->belongsTo(ProcurementRequestItem::class, 'procurement_request_item_id');
    }

    protected function validateDeletion(): void
    {
        if ($this->procurement_request_item_id !== null) {
            throw ValidationException::withMessages(['name' => __('This entry is a procurement record and cannot be deleted.')]);
        }
        if ($this->budgetLines()->exists() || $this->rates()->exists() || $this->charges()->exists()) {
            throw ValidationException::withMessages(['name' => __('This contract is still assigned to a budget line.')]);
        }
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'contract_task')->withTimestamps();
    }

    public function budgetLines(): HasMany
    {
        return $this->hasMany(BudgetLine::class);
    }

    public function rates(): HasMany
    {
        return $this->hasMany(ContractRate::class);
    }

    public function charges(): HasMany
    {
        return $this->hasMany(ContractCharge::class);
    }

    public function expectedAmountOn(string $date): int
    {
        return $this->rates()->where('effective_on', '<=', $date)->orderByDesc('effective_on')->first()?->totalCents() ?? $this->amount_cents;
    }

    public function getAmountEurAttribute(): ?string
    {
        return Eur::decimal($this->amount_cents);
    }

    public function setAmountEurAttribute(mixed $value): void
    {
        $this->amount_cents = Eur::parse($value, 'amount_eur');
    }

    public function getNoticeDueOnAttribute(): ?string
    {
        return $this->ends_on === null ? null : CarbonImmutable::parse($this->ends_on)->subMonthsNoOverflow($this->notice_months)->toDateString();
    }

    /** Full interval charges on the start-date anchor; no prorating, renewal or actual-payment inference. */
    public function plannedCostForYear(int $year): int
    {
        if ($this->automatic_expenses || $this->rates()->exists()) {
            return array_sum(array_column(app(ContractBilling::class)->plan($this, $year), 'expected_cents'));
        }
        if ($year < 2000 || $year > 2100 || $this->status === 'draft') {
            return 0;
        }
        $start = CarbonImmutable::parse($this->starts_on);
        $end = $this->ends_on === null ? CarbonImmutable::create($year, 12, 31) : CarbonImmutable::parse($this->ends_on);
        $months = match ($this->billing_interval) {
            'monthly' => 1, 'quarterly' => 3, 'yearly' => 12, default => 0
        };
        if ($months === 0) {
            return $start->year === $year && $start->lessThanOrEqualTo($end) ? $this->amount_cents : 0;
        }
        $total = 0;
        for ($index = 0; ; $index++) {
            $due = $start->addMonthsNoOverflow($index * $months);
            if ($due->year > $year || $due->greaterThan($end)) {
                break;
            }
            if ($due->year === $year) {
                $total += $this->amount_cents;
            }
        }

        return $total;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('domain-attachments')
            ->storeConversionsOnDisk('domain-attachments')
            ->acceptsMimeTypes(['application/pdf', 'image/png', 'image/jpeg']);
    }
}
