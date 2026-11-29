<?php

namespace App;

use App\Jobs\AnalyzeInvoice;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvoiceIntake
{
    public function upload(User $actor, UploadedFile $file): InvoiceInboxItem
    {
        Gate::forUser($actor->fresh())->authorize('create', InvoiceInboxItem::class);

        return Cache::lock('invoice-upload:'.hash_file('sha256', $file->getRealPath()), 60)->block(10,
            fn (): InvoiceInboxItem => $this->receive($file, ['source' => 'upload', 'uploaded_by_id' => $actor->id]));
    }

    /** @param array<string,mixed> $metadata */
    public function receive(UploadedFile $file, array $metadata = []): InvoiceInboxItem
    {
        $invalid = false;
        try {
            DocumentApproval::validateOriginal($file);
        } catch (ValidationException $exception) {
            if (($metadata['source'] ?? '') !== 'mailbox') {
                throw $exception;
            }
            $invalid = true;
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $existing = InvoiceInboxItem::where('sha256', $hash)->where('source', $metadata['source'] ?? 'upload')->first();
        if ($existing !== null) {
            return $existing;
        }
        $extension = strtolower($file->getClientOriginalExtension());
        $path = $file->storeAs('originals', Str::uuid().'.'.$extension, 'invoice-inbox');
        try {
            $item = DB::transaction(function () use ($file, $metadata, $hash, $path, $invalid): InvoiceInboxItem {
                $item = InvoiceInboxItem::firstOrCreate(['sha256' => $hash, 'source' => $metadata['source'] ?? 'upload'], [
                    ...Arr::only($metadata, ['source', 'uploaded_by_id', 'sender', 'subject', 'message_id', 'email_path', 'received_at']),
                    'original_filename' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 200),
                    'source_path' => $path, 'mime_type' => (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()),
                    'status' => $invalid ? 'failed' : 'received', 'error' => $invalid ? __('The file type does not match the file name. Please check the original; no automatic processing.') : null, 'received_at' => $metadata['received_at'] ?? now(),
                ]);
                if ($item->wasRecentlyCreated && ! $invalid) {
                    AnalyzeInvoice::dispatch($item->id)->afterCommit();
                }

                return $item;
            });
            if ($item->source_path !== $path) {
                Storage::disk('invoice-inbox')->delete($path);
            }

            return $item;
        } catch (\Throwable $exception) {
            Storage::disk('invoice-inbox')->delete($path);
            throw $exception;
        }
    }

    public function convert(User $actor, InvoiceInboxItem $item, array $data): DocumentApproval
    {
        return DB::transaction(function () use ($actor, $item, $data): DocumentApproval {
            $item = InvoiceInboxItem::lockForUpdate()->findOrFail($item->id);
            Gate::forUser($actor->fresh())->authorize('update', $item);
            if ($item->document_approval_id !== null) {
                throw ValidationException::withMessages(['original_file' => __('An approval process has already been created for this inbox item.')]);
            }
            if ($item->status === 'processing') {
                throw ValidationException::withMessages(['original_file' => __('The file is still being read. Please wait a moment.')]);
            }
            $file = new UploadedFile($item->originalPath(), $item->original_filename, $item->mime_type, null, true);
            $record = DocumentApproval::open($actor, $data, $file);
            $item->update(['status' => 'converted', 'document_approval_id' => $record->id, 'error' => null]);

            return $record;
        });
    }
}
