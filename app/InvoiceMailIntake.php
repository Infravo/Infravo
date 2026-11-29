<?php

namespace App;

use App\Jobs\AnalyzeInvoice;
use App\Jobs\ExtractInvoiceFileAttachments;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxFile;
use App\Models\InvoiceInboxItem;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvoiceMailIntake
{
    /**
     * @param  list<array{file:UploadedFile,key:string}>  $files
     * @param  array<string,mixed>  $metadata
     */
    public function receive(array $files, array $metadata): InvoiceInboxItem
    {
        $stored = [];
        try {
            return DB::transaction(function () use ($files, $metadata, &$stored): InvoiceInboxItem {
                $item = InvoiceInboxItem::where('mail_key', $metadata['mail_key'])->lockForUpdate()->first();
                if ($item === null) {
                    $item = InvoiceInboxItem::create([...Arr::only($metadata, ['mail_key', 'sender', 'subject', 'message_id', 'email_path', 'received_at']),
                        'source' => 'mailbox', 'original_filename' => __('E-mail attachments'), 'source_path' => 'pending', 'mime_type' => 'application/octet-stream',
                        'sha256' => hash('sha256', $metadata['mail_key']), 'status' => 'received']);
                }
                $new = $item->wasRecentlyCreated;
                if ($new && filled($item->email_path) && Storage::disk('invoice-inbox')->exists($item->email_path)) {
                    $item->update(['email_sha256' => hash_file('sha256', Storage::disk('invoice-inbox')->path($item->email_path))]);
                }
                foreach ($files as $input) {
                    if (InvoiceInboxFile::where('source_attachment_key', $input['key'])->exists()) {
                        continue;
                    }
                    $file = $input['file'];
                    $processable = true;
                    try {
                        DocumentApproval::validateOriginal($file);
                    } catch (ValidationException) {
                        $processable = false;
                    }
                    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
                    $path = $file->storeAs('mail-files', Str::uuid().'.bin', 'invoice-inbox');
                    $stored[] = $path;
                    $item->files()->create(['source_attachment_key' => $input['key'],
                        'original_filename' => mb_substr(basename(str_replace('\\', '/', (string) preg_replace('/[\x00-\x1F\x7F]/', '', $file->getClientOriginalName()))), 0, 200),
                        'source_path' => $path, 'mime_type' => $mime, 'sha256' => hash_file('sha256', $file->getRealPath()),
                        'is_processable' => $processable, 'attachments_status' => $mime === 'application/pdf' ? 'pending' : 'ready']);
                }
                if ($new) {
                    $primary = $item->files()->where('is_processable', true)->first();
                    if ($primary !== null) {
                        $item->usePrimaryFile($primary);
                    } else {
                        $item->useEmailOriginal();
                    }
                }
                foreach ($item->files()->where('mime_type', 'application/pdf')->where('attachments_status', 'pending')->get() as $document) {
                    ExtractInvoiceFileAttachments::dispatch($document->id)->afterCommit();
                }
                if ($item->status === 'received' && ($item->isEmailOriginal() || $item->primaryFile?->is_processable)) {
                    AnalyzeInvoice::dispatch($item->id)->afterCommit();
                }
                $item->wasRecentlyCreated = $new;

                return $item;
            });
        } catch (\Throwable $exception) {
            foreach ($stored as $path) {
                if (! InvoiceInboxFile::where('source_path', $path)->exists()) {
                    Storage::disk('invoice-inbox')->delete($path);
                }
            }
            throw $exception;
        }
    }

    public function selectPrimary(User $actor, InvoiceInboxItem $item, int $fileId): void
    {
        DB::transaction(function () use ($actor, $item, $fileId): void {
            $item = InvoiceInboxItem::lockForUpdate()->findOrFail($item->id);
            Gate::forUser($actor->fresh())->authorize('update', $item);
            $this->ensureEditable($item);
            $file = $item->files()->lockForUpdate()->findOrFail($fileId);
            abort_unless($file->is_processable, 422);
            $item->usePrimaryFile($file);
            AnalyzeInvoice::dispatch($item->id)->afterCommit();
        });
    }

    public function selectMessage(User $actor, InvoiceInboxItem $item): void
    {
        DB::transaction(function () use ($actor, $item): void {
            $item = InvoiceInboxItem::lockForUpdate()->findOrFail($item->id);
            Gate::forUser($actor->fresh())->authorize('update', $item);
            $this->ensureEditable($item);
            $item->useEmailOriginal();
            AnalyzeInvoice::dispatch($item->id)->afterCommit();
        });
    }

    public function split(User $actor, InvoiceInboxItem $item, int $fileId): InvoiceInboxItem
    {
        return DB::transaction(function () use ($actor, $item, $fileId): InvoiceInboxItem {
            $item = InvoiceInboxItem::lockForUpdate()->findOrFail($item->id);
            Gate::forUser($actor->fresh())->authorize('update', $item);
            Gate::forUser($actor->fresh())->authorize('create', InvoiceInboxItem::class);
            $this->ensureEditable($item);
            $file = $item->files()->lockForUpdate()->findOrFail($fileId);
            if (! $file->is_processable || $file->attachments_status === 'processing' || ($item->files()->count() < 2 && ! $item->isEmailOriginal())) {
                throw ValidationException::withMessages(['file' => __('Splitting off requires at least two files and a supported invoice document. Please wait for processing to finish.')]);
            }
            $file->path();
            $separated = InvoiceInboxItem::create([...Arr::only($item->getAttributes(), ['sender', 'subject', 'message_id', 'email_path', 'email_sha256', 'email_body_text', 'email_error', 'received_at']),
                'source' => 'mailbox', 'split_from_id' => $item->id, 'original_filename' => $file->original_filename,
                'source_path' => $file->source_path, 'mime_type' => $file->mime_type, 'sha256' => $file->sha256, 'status' => 'received']);
            $file->update(['invoice_inbox_item_id' => $separated->id]);
            foreach ($item->media()->where('collection_name', InvoiceAttachments::COLLECTION)->where('custom_properties->source_file_id', $file->id)->get() as $media) {
                $media->forceFill(['model_id' => $separated->id])->save();
            }
            $separated->usePrimaryFile($file);
            if ($item->primary_file_id === $file->id) {
                $replacement = $item->files()->where('is_processable', true)->first() ?? $item->files()->firstOrFail();
                $item->usePrimaryFile($replacement);
                if ($replacement->is_processable) {
                    AnalyzeInvoice::dispatch($item->id)->afterCommit();
                }
            }
            AnalyzeInvoice::dispatch($separated->id)->afterCommit();
            activity('invoice-inbox')->performedOn($item)->causedBy($actor)->event('file_split')
                ->withProperties(['file' => $file->original_filename, 'new_inbox_id' => $separated->id])->log('E-mail attachment split off into its own inbox item');

            return $separated;
        });
    }

    private function ensureEditable(InvoiceInboxItem $item): void
    {
        if ($item->isExtracting() || $item->document_approval_id !== null || $item->status === 'ignored') {
            throw ValidationException::withMessages(['file' => __('The inbox item is being processed or has already been completed. It cannot be split right now.')]);
        }
    }
}
