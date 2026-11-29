<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class DocumentVersion extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'size' => 'integer', 'media_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw ValidationException::withMessages(['original' => __('Original versions are kept unchanged.')]));
        static::deleting(fn () => throw ValidationException::withMessages(['original' => __('Original versions are kept unchanged.')]));
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocumentApproval::class, 'document_approval_id');
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }
}
