<?php

namespace App\Jobs;

use App\InvoiceAttachments;
use App\Models\InvoiceInboxFile;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ExtractInvoiceFileAttachments implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 90;

    public int $uniqueFor = 300;

    public function __construct(public int $fileId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->fileId;
    }

    public function handle(InvoiceAttachments $attachments): void
    {
        $file = DB::transaction(function (): ?InvoiceInboxFile {
            $file = InvoiceInboxFile::lockForUpdate()->find($this->fileId);
            if ($file === null || $file->mime_type !== 'application/pdf' || $file->attachments_status === 'ready') {
                return null;
            }
            $file->update(['attachments_status' => 'processing']);

            return $file;
        });
        if ($file === null) {
            return;
        }
        try {
            $attachments->extract($file->inbox, $file);
        } catch (\Throwable) {
            $file->update(['attachments_status' => 'failed', 'attachment_warnings' => [__('The embedded attachments of this file could not be read.')]]);
        }
    }

    public function failed(?\Throwable $exception): void
    {
        InvoiceInboxFile::whereKey($this->fileId)->where('attachments_status', 'processing')->update([
            'attachments_status' => 'failed', 'attachment_warnings' => json_encode([__('Processing of the PDF attachments was interrupted.')], JSON_THROW_ON_ERROR),
        ]);
    }
}
