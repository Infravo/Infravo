<?php

namespace App\Models;

use Database\Factories\InvoiceInboxFileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class InvoiceInboxFile extends Model
{
    /** @use HasFactory<InvoiceInboxFileFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['source_path', 'source_attachment_key'];

    protected function casts(): array
    {
        return ['is_processable' => 'boolean', 'attachment_warnings' => 'array'];
    }

    public function inbox(): BelongsTo
    {
        return $this->belongsTo(InvoiceInboxItem::class, 'invoice_inbox_item_id');
    }

    public function path(): string
    {
        $root = realpath(Storage::disk('invoice-inbox')->path(''));
        $path = realpath(Storage::disk('invoice-inbox')->path($this->source_path));
        abort_unless($root !== false && $path !== false && is_file($path) && str_starts_with($path, $root.DIRECTORY_SEPARATOR), 404);
        abort_unless(hash_equals($this->sha256, hash_file('sha256', $path)), 409);

        return $path;
    }

    public function url(bool $preview = false): string
    {
        return route('infravo.invoices.file', ['invoice' => $this->invoice_inbox_item_id, 'file' => $this, 'mode' => $preview ? 'preview' : 'download']);
    }
}
