<?php

namespace App\Models;

use App\Eur;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContractCharge extends OperationsRecord
{
    protected $fillable = ['contract_id', 'budget_line_id', 'period_start', 'period_end', 'due_on', 'expected_cents', 'price_snapshot', 'status'];

    protected $attributes = ['status' => 'scheduled'];

    protected function casts(): array
    {
        return ['expected_cents' => 'integer', 'price_snapshot' => 'array'];
    }

    protected function validationRules(): array
    {
        return ['contract_id' => ['required', 'exists:contracts,id'], 'budget_line_id' => ['required', 'exists:budget_lines,id'],
            'period_start' => ['required', 'date_format:Y-m-d', Rule::unique('contract_charges')->where('contract_id', $this->contract_id)->ignore($this->id)],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start'], 'due_on' => ['required', 'date_format:Y-m-d'],
            'expected_cents' => ['required', 'integer', 'min:0', 'max:'.Eur::MAX_CENTS],
            'price_snapshot' => ['required', 'json'], 'status' => ['required', Rule::in(['scheduled', 'cancelled'])]];
    }

    protected function validateRelationships(): void
    {
        $line = $this->line()->firstOrFail();
        if ($line->contract_id !== $this->contract_id || (int) substr($this->period_start, 0, 4) !== $line->budget->year) {
            throw ValidationException::withMessages(['budget_line_id' => __('Contract and service year must match the budget line.')]);
        }
        if ($this->exists && $this->expense()->where('status', 'confirmed')->exists() && $this->isDirty()) {
            throw ValidationException::withMessages(['status' => __('Confirmed periods cannot be changed.')]);
        }
    }

    protected function validateDeletion(): void
    {
        throw ValidationException::withMessages(['status' => __('Billing periods are cancelled, not deleted.')]);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class, 'budget_line_id');
    }

    public function expense(): HasOne
    {
        return $this->hasOne(BudgetExpense::class);
    }
}
