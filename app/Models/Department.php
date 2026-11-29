<?php

namespace App\Models;

use App\DocumentAccess;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Department extends OperationsRecord
{
    protected $fillable = ['name', 'cost_center', 'approver_id', 'active'];

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['approver_id' => 'integer', 'active' => 'boolean'];
    }

    protected function validationRules(): array
    {
        return ['name' => ['required', 'string', 'max:255', Rule::unique('departments')->ignore($this->id)],
            'cost_center' => ['required', 'string', 'max:120'], 'active' => ['boolean'],
            'approver_id' => ['nullable', 'integer', 'exists:users,id']];
    }

    protected function validateRelationships(): void
    {
        if ($this->isDirty('approver_id') && $this->approver_id !== null
            && ! DocumentAccess::canApprove(User::findOrFail($this->approver_id))) {
            throw ValidationException::withMessages(['approver_id' => __('This person is not permitted to approve documents.')]);
        }
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DocumentApproval::class);
    }

    public function isInUse(): bool
    {
        return $this->documents()->exists() || InvoiceInboxItem::where('department_id', $this->id)->exists()
            || InvoiceRoutingRule::where('department_id', $this->id)->exists();
    }

    protected function validateDeletion(): void
    {
        if ($this->isInUse()) {
            throw ValidationException::withMessages(['name' => __('The department is in use. Please deactivate it instead.')]);
        }
    }
}
