<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoftwareInstallation extends Model
{
    use HasFactory;

    protected $fillable = ['asset_id', 'version', 'note'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    public function isManual(): bool
    {
        return $this->source === 'manual';
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(SoftwareProduct::class, 'software_product_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function intuneDevice(): BelongsTo
    {
        return $this->belongsTo(IntuneDevice::class);
    }
}
