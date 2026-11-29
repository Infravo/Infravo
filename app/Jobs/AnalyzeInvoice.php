<?php

namespace App\Jobs;

use App\InvoiceEmail;
use App\InvoiceExtractor;
use App\InvoiceRouting;
use App\Models\InvoiceInboxItem;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class AnalyzeInvoice implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 270;

    public bool $failOnTimeout = true;

    public int $tries = 2;

    public int $uniqueFor = 600;

    public function __construct(public int $itemId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->itemId;
    }

    public function handle(InvoiceExtractor $extractor): void
    {
        $token = Str::uuid()->toString();
        $item = DB::transaction(function () use ($token): ?InvoiceInboxItem {
            $item = InvoiceInboxItem::lockForUpdate()->find($this->itemId);
            if ($item === null || $item->document_approval_id !== null || in_array($item->status, ['processing', 'ignored'], true)) {
                return null;
            }
            $item->update(['status' => 'processing', 'processing_token' => $token, 'error' => null]);

            return $item;
        });
        if ($item === null) {
            return;
        }
        try {
            if (filled($item->email_sha256) && ! $item->isEmailOriginal()) {
                try {
                    app(InvoiceEmail::class)->read($item);
                } catch (Throwable) {
                }
            }
            $result = $extractor->extract($item);
            $updated = InvoiceInboxItem::whereKey($item->id)->where('processing_token', $token)->whereNull('document_approval_id')->update([
                'status' => 'review', 'extraction_method' => $result['method'], 'extracted_text' => mb_substr($result['text'], 0, 150000),
                'suggested_data' => json_encode($result['data'], JSON_THROW_ON_ERROR), 'processing_token' => null,
            ]);
            if ($updated > 0) {
                app(InvoiceRouting::class)->apply($item->fresh());
            }
        } catch (Throwable) {
            InvoiceInboxItem::whereKey($item->id)->where('processing_token', $token)->update(['status' => 'failed', 'processing_token' => null,
                'error' => __('The document could not be read automatically. Check the original or read it again.')]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        InvoiceInboxItem::whereKey($this->itemId)->where('status', 'processing')->whereNull('document_approval_id')
            ->update(['status' => 'failed', 'processing_token' => null, 'error' => __('Processing was interrupted. Please read it again.')]);
    }
}
