<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class DocumentDecision extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['document_approval_id' => 'integer', 'document_version_id' => 'integer', 'revision' => 'integer', 'actor_id' => 'integer', 'snapshot' => 'array', 'authority' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw ValidationException::withMessages(['status' => __('Approval decisions cannot be changed afterwards.')]));
        static::deleting(fn () => throw ValidationException::withMessages(['status' => __('Approval decisions are kept as a record.')]));
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocumentApproval::class, 'document_approval_id');
    }
}
