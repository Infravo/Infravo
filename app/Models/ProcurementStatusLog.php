<?php

namespace App\Models;

use App\ProcurementStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class ProcurementStatusLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['from_status' => ProcurementStatus::class, 'to_status' => ProcurementStatus::class, 'meta' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(fn () => throw ValidationException::withMessages(['status' => __('The status history cannot be changed.')]));
        static::deleting(fn () => throw ValidationException::withMessages(['status' => __('The status history cannot be changed.')]));
    }
}
