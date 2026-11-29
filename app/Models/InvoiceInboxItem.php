<?php

namespace App\Models;

use App\InvoiceAttachments;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class InvoiceInboxItem extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, LogsActivity;

    protected $guarded = ['id'];

    protected $hidden = ['source_path', 'email_path', 'processing_token', 'mail_key', 'email_sha256', 'email_body_text'];

    public const array STATUSES = ['received' => 'Received', 'processing' => 'Extracting', 'review' => 'Review required',
        'failed' => 'Extraction failed', 'converted' => 'Approval created', 'ignored' => 'Ignored'];

    protected function casts(): array
    {
        return ['department_id' => 'integer', 'suggested_approver_id' => 'integer', 'routing_rule_id' => 'integer', 'primary_file_id' => 'integer', 'suggested_data' => 'array', 'received_at' => 'datetime'];
    }

    public function isExtracting(): bool
    {
        return in_array($this->status, ['received', 'processing'], true);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocumentApproval::class, 'document_approval_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function suggestedApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suggested_approver_id');
    }

    public function routingRule(): BelongsTo
    {
        return $this->belongsTo(InvoiceRoutingRule::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(InvoiceInboxFile::class)->orderBy('id');
    }

    public function primaryFile(): BelongsTo
    {
        return $this->belongsTo(InvoiceInboxFile::class, 'primary_file_id');
    }

    public function splitFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'split_from_id');
    }

    public function splits(): HasMany
    {
        return $this->hasMany(self::class, 'split_from_id');
    }

    public function usePrimaryFile(InvoiceInboxFile $file): void
    {
        abort_unless($file->invoice_inbox_item_id === $this->id, 404);
        $file->path();
        $this->fill(['primary_file_id' => $file->id, 'original_filename' => $file->original_filename,
            'source_path' => $file->source_path, 'sha256' => $file->sha256, 'mime_type' => $file->mime_type,
            'status' => $file->is_processable ? 'received' : 'failed', 'suggested_data' => null, 'extracted_text' => null,
            'extraction_method' => null, 'processing_token' => null, 'department_id' => null, 'suggested_approver_id' => null, 'routing_rule_id' => null,
            'error' => $file->is_processable ? null : __('Not a supported invoice document. Please check the files manually.')])->save();
        $this->unsetRelation('primaryFile');
    }

    public function hasPendingFileAttachments(): bool
    {
        return $this->files()->whereIn('attachments_status', ['pending', 'processing'])->exists();
    }

    public function isEmailOriginal(): bool
    {
        return $this->source === 'mailbox' && filled($this->email_path) && $this->source_path === $this->email_path && $this->primary_file_id === null;
    }

    public function emailPath(): string
    {
        abort_unless(filled($this->email_path) && filled($this->email_sha256), 404);
        $root = realpath(Storage::disk('invoice-inbox')->path(''));
        $path = realpath(Storage::disk('invoice-inbox')->path($this->email_path));
        abort_unless($root && $path && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path), 404);
        abort_unless(hash_equals($this->email_sha256, hash_file('sha256', $path)), 409);

        return $path;
    }

    public function useEmailOriginal(): void
    {
        $this->emailPath();
        $this->fill(['primary_file_id' => null, 'original_filename' => __('E-mail message.eml'), 'source_path' => $this->email_path,
            'sha256' => $this->email_sha256, 'mime_type' => 'message/rfc822', 'status' => 'received', 'suggested_data' => null,
            'extracted_text' => null, 'extraction_method' => null, 'processing_token' => null, 'department_id' => null,
            'suggested_approver_id' => null, 'routing_rule_id' => null, 'error' => null])->save();
        $this->unsetRelation('primaryFile');
    }

    public function originalPath(): string
    {
        $root = realpath(Storage::disk('invoice-inbox')->path(''));
        $path = realpath(Storage::disk('invoice-inbox')->path($this->source_path));
        abort_unless($root !== false && $path !== false && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path), 404);
        abort_unless(hash_equals($this->sha256, hash_file('sha256', $path)), 409);

        return $path;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(InvoiceAttachments::COLLECTION)->useDisk('invoice-inbox');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('invoice-inbox')->logOnly(['status', 'original_filename', 'document_approval_id', 'department_id', 'suggested_approver_id', 'routing_rule_id'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
