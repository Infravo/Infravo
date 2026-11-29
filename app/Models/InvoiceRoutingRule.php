<?php

namespace App\Models;

use App\InvoiceRouting;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;

class InvoiceRoutingRule extends OperationsRecord
{
    protected $fillable = ['supplier_name', 'context', 'source_currency', 'department_id', 'approver_id', 'cost_center', 'active'];

    protected $attributes = ['active' => true, 'confirmation_count' => 0];

    protected function casts(): array
    {
        return ['last_document_id' => 'integer', 'confirmed_by_id' => 'integer', 'department_id' => 'integer', 'approver_id' => 'integer', 'active' => 'boolean',
            'confirmation_count' => 'integer', 'last_confirmed_at' => 'datetime'];
    }

    public function save(array $options = []): bool
    {
        $this->supplier_key = InvoiceRouting::supplierKey($this->supplier_name);

        return parent::save($options);
    }

    protected function validationRules(): array
    {
        return ['supplier_name' => ['required', 'string', 'max:255'], 'supplier_key' => ['required', 'string', 'size:64'],
            'context' => ['required', Rule::in(array_keys(InvoiceRouting::CONTEXTS))],
            'source_currency' => ['required', 'string', 'size:3'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'approver_id' => ['nullable', 'required_without:department_id', 'integer', 'exists:users,id', Rule::prohibitedIf($this->department_id !== null)],
            'cost_center' => ['required', 'string', 'max:120'], 'active' => ['boolean']];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }
}
