<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class ExternalServiceContact extends OperationsRecord
{
    protected $fillable = ['external_service_provider_id', 'name', 'role', 'email', 'phone', 'mobile', 'note'];

    protected function validationRules(): array
    {
        return [
            'external_service_provider_id' => ['required', 'integer', 'exists:external_service_providers,id'],
            'name' => ['required', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function validateRelationships(): void
    {
        if ($this->exists && $this->isDirty('external_service_provider_id')) {
            throw ValidationException::withMessages(['external_service_provider_id' => __('A contact person cannot be moved to another company.')]);
        }
        $this->authorizeReference($this->provider()->lockForUpdate()->first(), 'external_service_provider_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ExternalServiceProvider::class, 'external_service_provider_id');
    }
}
