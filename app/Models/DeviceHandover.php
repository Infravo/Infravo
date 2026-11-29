<?php

namespace App\Models;

use App\DomainAttachments;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class DeviceHandover extends OperationsRecord implements HasMedia
{
    use InteractsWithMedia;

    public const array KINDS = ['issue' => 'Device issue', 'return' => 'Device return'];

    protected $fillable = ['kind', 'user_id', 'recipient_name', 'handed_over_on', 'note'];

    protected $attributes = ['kind' => 'issue'];

    protected function casts(): array
    {
        return ['handed_over_on' => 'date:Y-m-d', 'signed_at' => 'datetime'];
    }

    protected function validationRules(): array
    {
        return [
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'recipient_name' => ['required', 'string', 'max:255'],
            'handed_over_on' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function getNumberAttribute(): string
    {
        return __('HO-:number', ['number' => str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT)]);
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk(DomainAttachments::DISK)->storeConversionsOnDisk(DomainAttachments::DISK)
            ->acceptsMimeTypes(['application/pdf', 'image/png', 'image/jpeg']);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'asset_device_handover')->withTimestamps()->orderBy('asset_tag');
    }

    /** @param array<int, int|string> $assetIds */
    public function syncAuthorizedAssets(array $assetIds, bool $authorize = true): void
    {
        $assets = Asset::query()->whereKey(array_unique(array_map('intval', $assetIds)))->get();
        foreach ($authorize ? $assets : [] as $asset) {
            Gate::authorize('view', $asset);
        }
        $this->assets()->sync($assets->modelKeys());
        $this->unsetRelation('assets');
    }

    protected function validateDeletion(): void
    {
        if ($this->isSigned()) {
            throw ValidationException::withMessages(['recipient_name' => __('Signed handover protocols cannot be deleted.')]);
        }
    }
}
