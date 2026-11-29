<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SoftwareProduct extends OperationsRecord
{
    public const array SOURCES = ['intune' => 'Intune', 'manual' => 'Manual'];

    protected $fillable = ['name', 'vendor', 'required_seats', 'aliases', 'is_ignored', 'note'];

    protected $attributes = ['source' => 'manual', 'is_ignored' => false];

    protected function casts(): array
    {
        return ['aliases' => 'array', 'is_ignored' => 'boolean', 'required_seats' => 'integer'];
    }

    public static function keyFor(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    protected function name(): Attribute
    {
        return Attribute::make(set: fn (mixed $value): array => [
            'name' => is_string($value) ? trim($value) : $value,
            'name_key' => is_string($value) ? self::keyFor($value) : null,
        ]);
    }

    protected function validationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'name_key' => ['required', 'string', 'max:255', Rule::unique('software_products', 'name_key')->ignore($this->id)],
            'vendor' => ['nullable', 'string', 'max:255'],
            'required_seats' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'source' => ['required', Rule::in(array_keys(self::SOURCES))],
            'is_ignored' => ['boolean'],
            'note' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function validateRelationships(): void
    {
        Validator::make(['aliases' => $this->aliases], ['aliases' => ['nullable', 'array', 'max:50'], 'aliases.*' => ['string', 'max:255']], [
            'array' => __('Please provide a list of names.'), 'max' => __('The value is too large.'),
        ])->validate();
    }

    public function serviceProviders(): BelongsToMany
    {
        return $this->belongsToMany(ExternalServiceProvider::class, 'external_service_provider_software_product')->withTimestamps();
    }

    public function supportTickets(): BelongsToMany
    {
        return $this->belongsToMany(SupportTicket::class, 'software_product_support_ticket')->withTimestamps();
    }

    public function installations(): HasMany
    {
        return $this->hasMany(SoftwareInstallation::class);
    }

    public function licenses(): HasMany
    {
        return $this->hasMany(SoftwareLicense::class);
    }

    public function advisoryMatches(): HasMany
    {
        return $this->hasMany(SoftwareAdvisoryMatch::class);
    }

    protected function validateDeletion(): void
    {
        if ($this->supportTickets()->exists()) {
            throw ValidationException::withMessages(['name' => __('This software is linked to support tickets. It can be ignored instead.')]);
        }
        if ($this->installations()->exists()) {
            throw ValidationException::withMessages(['name' => __('This software is still recorded as installed. Please remove the installations first or ignore the software.')]);
        }
    }
}
