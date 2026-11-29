<?php

namespace App\Models;

use App\Eur;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class ProcurementRequestItem extends Model
{
    use HasFactory;

    public const array CATEGORIES = ['hardware' => 'Hardware', 'accessory' => 'Accessory', 'software' => 'Software', 'license' => 'License / Subscription', 'service' => 'Service'];

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['quantity_hundredths' => 'integer', 'unit_price_cents' => 'integer', 'received_hundredths' => 'integer', 'sap_line_num' => 'integer', 'budget_line_id' => 'integer', 'supplier_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(fn () => throw ValidationException::withMessages(['items' => __('Items can only be changed through the request.')]));
        static::deleting(fn () => throw ValidationException::withMessages(['items' => __('Items can only be changed through the request.')]));
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ProcurementRequest::class, 'procurement_request_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function getQuantityAttribute(): string
    {
        return Eur::decimal($this->quantity_hundredths);
    }

    public function getUnitPriceEurAttribute(): string
    {
        return Eur::decimal($this->unit_price_cents);
    }

    public function getLineTotalCentsAttribute(): int
    {
        return intdiv($this->quantity_hundredths * $this->unit_price_cents + 50, 100);
    }
}
