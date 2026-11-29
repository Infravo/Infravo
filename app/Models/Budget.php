<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Budget extends OperationsRecord
{
    protected $fillable = ['year', 'name', 'note', 'amount_basis'];

    protected $attributes = ['amount_basis' => 'unspecified'];

    public const array AMOUNT_BASES = ['unspecified' => 'Not yet specified', 'net' => 'Net', 'gross' => 'Gross'];

    protected function casts(): array
    {
        return ['year' => 'integer'];
    }

    protected function validationRules(): array
    {
        return ['year' => ['required', 'integer', 'min:2000', 'max:2100', Rule::unique('budgets')->ignore($this->id)],
            'name' => ['required', 'string', 'max:255'], 'note' => ['nullable', 'string', 'max:10000'], 'amount_basis' => ['required', Rule::in(array_keys(self::AMOUNT_BASES))]];
    }

    protected function validateRelationships(): void
    {
        if ($this->exists && $this->isDirty('amount_basis') && $this->getRawOriginal('amount_basis') !== 'unspecified' && BudgetExpense::whereHas('line', fn ($query) => $query->where('budget_id', $this->id))->exists()) {
            throw ValidationException::withMessages(['amount_basis' => __('A budget with expenses cannot be switched between net and gross.')]);
        }
        if ($this->exists && $this->isDirty('year') && $this->lines()->exists()) {
            throw ValidationException::withMessages(['year' => __('A budget with lines cannot be moved to another year.')]);
        }
    }

    protected function validateDeletion(): void
    {
        if ($this->lines()->exists()) {
            throw ValidationException::withMessages(['name' => __('A budget with lines cannot be deleted.')]);
        }
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class);
    }

    /** Loads planned, actual and expected totals as subqueries so tables do not sum again per row and column. */
    public function scopeWithFigures(Builder $query): Builder
    {
        $signed = 'COALESCE(SUM('.BudgetLine::SIGNED_AMOUNT.'), 0)';
        $inBudget = fn (Builder $query): Builder => $query->whereColumn('budget_lines.budget_id', 'budgets.id');

        return $query->addSelect([
            'figure_planned_cents' => BudgetLine::query()->whereColumn('budget_lines.budget_id', 'budgets.id')->selectRaw('COALESCE(SUM(budget_lines.planned_cents), 0)'),
            'figure_actual_cents' => BudgetExpense::query()->confirmed()->whereHas('line', $inBudget)->selectRaw($signed),
            'figure_expected_charges_cents' => self::expectedChargesQuery()->whereHas('line', $inBudget)->selectRaw('COALESCE(SUM(contract_charges.expected_cents), 0)'),
            'figure_expected_manual_cents' => self::expectedManualQuery()->whereHas('line', $inBudget)->selectRaw($signed),
        ]);
    }

    public function plannedCents(): int
    {
        if (array_key_exists('figure_planned_cents', $this->attributes)) {
            return (int) $this->attributes['figure_planned_cents'];
        }

        return (int) $this->lines()->sum('planned_cents');
    }

    public function actualCents(): int
    {
        if (array_key_exists('figure_actual_cents', $this->attributes)) {
            return (int) $this->attributes['figure_actual_cents'];
        }

        return (int) BudgetExpense::query()->confirmed()->whereHas('line', fn ($query) => $query->where('budget_id', $this->id))->sum(DB::raw(BudgetLine::SIGNED_AMOUNT));
    }

    public function expectedCents(): int
    {
        if (array_key_exists('figure_expected_charges_cents', $this->attributes)) {
            return (int) $this->attributes['figure_expected_charges_cents'] + (int) $this->attributes['figure_expected_manual_cents'];
        }
        $inBudget = fn (Builder $query): Builder => $query->where('budget_lines.budget_id', $this->id);

        return (int) self::expectedChargesQuery()->whereHas('line', $inBudget)->sum('contract_charges.expected_cents')
            + (int) self::expectedManualQuery()->whereHas('line', $inBudget)->sum(DB::raw(BudgetLine::SIGNED_AMOUNT));
    }

    public function forecastCents(): int
    {
        return $this->actualCents() + $this->expectedCents();
    }

    public function remainingCents(): int
    {
        return $this->plannedCents() - $this->actualCents();
    }

    /** Scheduled contract periods not yet booked as actual or cancelled. */
    private static function expectedChargesQuery(): Builder
    {
        return ContractCharge::query()->where('contract_charges.status', 'scheduled')
            ->whereDoesntHave('expense', fn (Builder $query): Builder => $query->whereIn('budget_expenses.status', ['confirmed', 'cancelled']));
    }

    /** Manually expected expenses without a contract period. */
    private static function expectedManualQuery(): Builder
    {
        return BudgetExpense::query()->where('budget_expenses.status', 'expected')->whereNull('budget_expenses.contract_charge_id');
    }
}
