<?php

namespace App\Models;

use App\Eur;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContractRate extends OperationsRecord
{
    protected $fillable = ['contract_id', 'effective_on', 'cost_model', 'base_cents', 'unit_cents', 'quantity', 'note'];

    protected $attributes = ['cost_model' => 'fixed', 'base_cents' => 0, 'unit_cents' => 0, 'quantity' => 0];

    public const array COST_MODELS = ['fixed' => 'Fixed amount', 'per_seat' => 'Base price + licenses', 'variable' => 'Variable / estimate'];

    protected function casts(): array
    {
        return ['base_cents' => 'integer', 'unit_cents' => 'integer', 'quantity' => 'integer'];
    }

    protected function validationRules(): array
    {
        return ['contract_id' => ['required', 'exists:contracts,id'],
            'effective_on' => ['required', 'date_format:Y-m-d', Rule::unique('contract_rates')->where('contract_id', $this->contract_id)->ignore($this->id)],
            'cost_model' => ['required', Rule::in(array_keys(self::COST_MODELS))],
            'base_cents' => ['required', 'integer', 'min:0', 'max:'.Eur::MAX_CENTS],
            'unit_cents' => ['required', 'integer', 'min:0', 'max:'.Eur::MAX_CENTS],
            'quantity' => ['required', 'integer', 'between:0,100000'], 'note' => ['nullable', 'string', 'max:255']];
    }

    protected function validateRelationships(): void
    {
        $this->authorizeReference($this->contract()->first(), 'contract_id');
        if ($this->exists && $this->isDirty()) {
            throw ValidationException::withMessages(['effective_on' => __('Price versions are kept as history. Please create a new price version.')]);
        }
        if ($this->totalCents() > Eur::MAX_CENTS) {
            throw ValidationException::withMessages(['quantity' => __('The total amount is too large.')]);
        }
    }

    protected function validateDeletion(): void
    {
        throw ValidationException::withMessages(['effective_on' => __('Price versions are kept as history.')]);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function totalCents(): int
    {
        return $this->base_cents + ($this->cost_model === 'per_seat' ? $this->unit_cents * $this->quantity : 0);
    }
}
