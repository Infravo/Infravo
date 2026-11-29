<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class ExternalServiceProvider extends OperationsRecord
{
    protected $fillable = ['name', 'specialty', 'email', 'phone', 'website', 'address', 'note'];

    protected function validationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'specialty' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url:http,https', 'max:2048'],
            'address' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:10000'],
        ];
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(ExternalServiceContact::class);
    }

    public function softwareProducts(): BelongsToMany
    {
        return $this->belongsToMany(SoftwareProduct::class, 'external_service_provider_software_product')->withTimestamps();
    }

    protected function validateDeletion(): void
    {
        if ($this->contacts()->exists()) {
            throw ValidationException::withMessages(['name' => __('This service provider still has contact persons. Please remove the contacts first.')]);
        }
    }
}
