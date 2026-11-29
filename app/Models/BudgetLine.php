<?php

namespace App\Models;

use App\Eur;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BudgetLine extends OperationsRecord
{
    /** Credit notes reduce the total. */
    public const string SIGNED_AMOUNT = "CASE WHEN budget_expenses.kind = 'credit' THEN -budget_expenses.amount_cents ELSE budget_expenses.amount_cents END";

    protected $fillable = ['budget_id', 'code', 'name', 'category', 'planned_cents', 'planned_eur', 'contract_id', 'note'];

    protected $attributes = ['category' => 'other', 'planned_cents' => 0];

    protected $appends = ['planned_eur'];

    public const array CATEGORIES = ['hardware' => 'Hardware', 'software' => 'Software / Licenses', 'telecom' => 'Telecommunications', 'infrastructure' => 'Infrastructure', 'services' => 'Services', 'other' => 'Other'];

    protected function casts(): array
    {
        return ['planned_cents' => 'integer'];
    }

    protected function validationRules(): array
    {
        return [
            'budget_id' => ['required', 'integer', 'exists:budgets,id'],
            'code' => ['required', 'string', 'max:80', Rule::unique('budget_lines')->where('budget_id', $this->budget_id)->ignore($this->id)],
            'name' => ['required', 'string', 'max:255'], 'category' => ['required', Rule::in(array_keys(self::CATEGORIES))],
            'planned_cents' => ['required', 'integer', 'min:0', 'max:'.Eur::MAX_CENTS],
            'contract_id' => ['nullable', 'integer', 'exists:contracts,id', Rule::unique('budget_lines')->where('budget_id', $this->budget_id)->ignore($this->id)],
            'note' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function validateRelationships(): void
    {
        if ($this->contract_id !== null && ($this->isDirty('contract_id') || $this->isDirty('budget_id'))
            && self::where('budget_id', $this->budget_id)->where('contract_id', $this->contract_id)->when($this->exists, fn (Builder $query): Builder => $query->whereKeyNot($this->id))->exists()) {
            throw ValidationException::withMessages(['contract_id' => __('This contract already has a line in this annual budget. Invoices can be split across further lines.')]);
        }
        $this->authorizeReference($this->budget()->lockForUpdate()->first(), 'budget_id');
        $this->authorizeReference($this->contract()->lockForUpdate()->first(), 'contract_id');
        if ($this->exists && $this->isDirty('budget_id') && $this->expenses()->exists()) {
            throw ValidationException::withMessages(['budget_id' => __('A line with actual expenses cannot be moved to another budget.')]);
        }
        if ($this->exists && $this->isDirty('budget_id') && $this->procurementItems()->exists()) {
            throw ValidationException::withMessages(['budget_id' => __('A line linked to procurements cannot be moved to another annual budget.')]);
        }
        if ($this->exists && $this->isDirty(['budget_id', 'contract_id']) && $this->charges()->exists()) {
            throw ValidationException::withMessages(['contract_id' => __('A line with billing periods cannot be assigned to another contract or year.')]);
        }
    }

    protected function validateDeletion(): void
    {
        if ($this->procurementItems()->exists()) {
            throw ValidationException::withMessages(['name' => __('This budget line is still used by procurement items. Change the assignment there first.')]);
        }
        if ($this->expenses()->exists() || $this->charges()->exists()) {
            throw ValidationException::withMessages(['name' => __('A line with actual expenses cannot be deleted.')]);
        }
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(BudgetExpense::class, 'budget_line_id');
    }

    public function procurementItems(): HasMany
    {
        return $this->hasMany(ProcurementRequestItem::class, 'budget_line_id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(ContractCharge::class);
    }

    /** Loads actual and expected totals as subqueries so tables do not sum again per row and column. */
    public function scopeWithFigures(Builder $query): Builder
    {
        $signed = 'COALESCE(SUM('.self::SIGNED_AMOUNT.'), 0)';

        return $query->addSelect([
            'figure_actual_cents' => BudgetExpense::query()->confirmed()->whereColumn('budget_expenses.budget_line_id', 'budget_lines.id')->selectRaw($signed),
            'figure_expected_charges_cents' => ContractCharge::query()->whereColumn('contract_charges.budget_line_id', 'budget_lines.id')
                ->where('contract_charges.status', 'scheduled')
                ->whereDoesntHave('expense', fn (Builder $query): Builder => $query->whereIn('budget_expenses.status', ['confirmed', 'cancelled']))
                ->selectRaw('COALESCE(SUM(contract_charges.expected_cents), 0)'),
            'figure_expected_manual_cents' => BudgetExpense::query()->whereColumn('budget_expenses.budget_line_id', 'budget_lines.id')
                ->where('budget_expenses.status', 'expected')->whereNull('budget_expenses.contract_charge_id')->selectRaw($signed),
        ]);
    }

    public function expectedCents(): int
    {
        if (array_key_exists('figure_expected_charges_cents', $this->attributes)) {
            return (int) $this->attributes['figure_expected_charges_cents'] + (int) $this->attributes['figure_expected_manual_cents'];
        }
        $charges = $this->charges()->where('status', 'scheduled')->whereDoesntHave('expense', fn (Builder $query): Builder => $query->whereIn('status', ['confirmed', 'cancelled']))->sum('expected_cents');
        $manual = $this->expenses()->where('status', 'expected')->whereNull('contract_charge_id')->sum(DB::raw(self::SIGNED_AMOUNT));

        return (int) $charges + (int) $manual;
    }

    public function forecastCents(): int
    {
        return $this->actualCents() + $this->expectedCents();
    }

    public function getPlannedEurAttribute(): ?string
    {
        return Eur::decimal($this->planned_cents);
    }

    public function setPlannedEurAttribute(mixed $value): void
    {
        $this->planned_cents = Eur::parse($value, 'planned_eur');
    }

    public function actualCents(): int
    {
        if (array_key_exists('figure_actual_cents', $this->attributes)) {
            return (int) $this->attributes['figure_actual_cents'];
        }

        return (int) $this->expenses()->confirmed()->sum(DB::raw(self::SIGNED_AMOUNT));
    }

    public function remainingCents(): int
    {
        return $this->planned_cents - $this->actualCents();
    }
}
