<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Supplier extends OperationsRecord
{
    protected $fillable = ['name', 'vat_id', 'customer_number', 'contact_name', 'email', 'phone', 'website', 'address', 'note'];

    protected function validationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('suppliers')->ignore($this->id)],
            'vat_id' => ['nullable', 'string', 'max:80'],
            'customer_number' => ['nullable', 'string', 'max:120'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url:http,https', 'max:2048'],
            'address' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:10000'],
        ];
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DocumentApproval::class);
    }

    public function procurementItems(): HasMany
    {
        return $this->hasMany(ProcurementRequestItem::class);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    protected function validateDeletion(): void
    {
        if ($this->contracts()->exists() || $this->documents()->exists() || $this->procurementItems()->exists() || $this->assets()->exists()) {
            throw ValidationException::withMessages(['name' => __('This supplier is still in use and cannot be deleted.')]);
        }
    }
}
