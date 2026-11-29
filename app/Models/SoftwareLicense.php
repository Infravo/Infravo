<?php

namespace App\Models;

use App\Eur;
use App\LocalDate;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;
use Spatie\Activitylog\Support\LogOptions;

class SoftwareLicense extends OperationsRecord
{
    public const array TYPES = ['per_device' => 'Per device', 'per_user' => 'Per user', 'subscription' => 'Subscription', 'site' => 'Site or volume license'];

    protected $fillable = ['software_product_id', 'name', 'license_type', 'seats', 'quantity', 'pack_size', 'unit_price_cents', 'unit_price_eur', 'supplier_id', 'contract_id', 'valid_until', 'license_key', 'note'];

    protected $hidden = ['license_key'];

    protected $appends = ['unit_price_eur'];

    protected $attributes = ['license_type' => 'per_device', 'pack_size' => 1];

    protected static function booted(): void
    {
        static::saving(function (self $license): void {
            if ($license->quantity !== null) {
                $license->seats = $license->quantity * max(1, (int) $license->pack_size);
            }
        });
        parent::booted();
    }

    protected function casts(): array
    {
        return ['seats' => 'integer', 'quantity' => 'integer', 'pack_size' => 'integer', 'unit_price_cents' => 'integer', 'valid_until' => 'date:Y-m-d', 'license_key' => 'encrypted'];
    }

    protected function validationRules(): array
    {
        return [
            'software_product_id' => ['required', 'integer', 'exists:software_products,id'],
            'name' => ['required', 'string', 'max:255'],
            'license_type' => ['required', Rule::in(array_keys(self::TYPES))],
            'seats' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'pack_size' => ['required', 'integer', 'min:1', 'max:1000000'],
            'unit_price_cents' => ['nullable', 'integer', 'min:0', 'max:'.Eur::MAX_CENTS],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'contract_id' => ['nullable', 'integer', 'exists:contracts,id'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'license_key' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function validateRelationships(): void
    {
        $this->authorizeReference($this->supplier()->lockForUpdate()->first(), 'supplier_id');
        $this->authorizeReference($this->contract()->lockForUpdate()->first(), 'contract_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return parent::getActivitylogOptions()->logExcept(['license_key']);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(SoftwareProduct::class, 'software_product_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function getUnitPriceEurAttribute(): ?string
    {
        return Eur::decimal($this->unit_price_cents);
    }

    public function setUnitPriceEurAttribute(mixed $value): void
    {
        $this->unit_price_cents = Eur::parse($value, 'unit_price_eur');
    }

    public function totalPriceCents(): ?int
    {
        return $this->unit_price_cents === null ? null : $this->unit_price_cents * ($this->quantity ?? 1);
    }

    public function isExpired(): bool
    {
        return $this->valid_until !== null && $this->valid_until->lt(LocalDate::today());
    }
}
