<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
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

    /** Installations on a device: entered on it by hand or reported by its linked Intune device. */
    #[Scope]
    protected function onAsset(Builder $query, int $assetId): void
    {
        $query->where(fn (Builder $installation) => $installation->where('asset_id', $assetId)
            ->orWhereIn('intune_device_id', IntuneDevice::where('asset_id', $assetId)->select('id')));
    }

    /** Installations on devices with the status "In use", directly or through the Intune device that reported them. */
    #[Scope]
    protected function onDeviceInUse(Builder $query): void
    {
        $inUse = Asset::query()->where('status', 'in_use')->select('id');
        $query->where(fn (Builder $installation) => $installation->whereIn('asset_id', $inUse)
            ->orWhereIn('intune_device_id', IntuneDevice::whereIn('asset_id', $inUse)->select('id')));
    }

    /** The device in the inventory, directly or through the Intune device that reported the installation. */
    public function device(): ?Asset
    {
        return $this->asset ?? $this->intuneDevice?->asset;
    }

    public function deviceName(): ?string
    {
        return $this->device()?->name ?? ($this->intuneDevice?->data['deviceName'] ?? null);
    }
}
