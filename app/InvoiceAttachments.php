<?php

namespace App;

use App\Models\InvoiceInboxFile;
use App\Models\InvoiceInboxItem;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class InvoiceAttachments
{
    public const string COLLECTION = 'embedded-attachments';

    /** @param array<string, mixed> $response */
    public function store(InvoiceInboxItem $invoice, array $response, ?InvoiceInboxFile $file = null): void
    {
        $file ??= $invoice->primaryFile;
        abort_unless($file === null || $file->invoice_inbox_item_id === $invoice->id, 404);
        $attachments = $response['attachments'] ?? [];
        if (! is_array($attachments) || count($attachments) > 20) {
            throw ValidationException::withMessages(['original' => __('The embedded attachments could not be read completely.')]);
        }
        $totalBytes = 0;
        $validated = [];
        foreach ($attachments as $attachment) {
            $encoded = $attachment['content'] ?? null;
            $name = $attachment['filename'] ?? null;
            $content = is_string($encoded) && strlen($encoded) <= 13981016 ? base64_decode($encoded, true) : false;
            if (! is_string($name) || $content === false || strlen($content) > 10485760 || ($totalBytes += strlen($content)) > 20971520) {
                throw ValidationException::withMessages(['original' => __('An embedded attachment is unreadable or too large.')]);
            }
            $filename = mb_substr(basename(str_replace('\\', '/', (string) preg_replace('/[\x00-\x1F\x7F]/', '', $name))), 0, 200);
            $validated[] = ['name' => in_array(trim($filename), ['', '.', '..'], true) ? __('Attachment') : $filename, 'content' => $content];
        }
        foreach ($validated as $attachment) {
            $hash = hash('sha256', $attachment['content']);
            if ($invoice->media()->where('collection_name', self::COLLECTION)->where('name', $attachment['name'])
                ->where('custom_properties->source_file_id', $file?->id)
                ->where('custom_properties->sha256', $hash)->exists()) {
                continue;
            }
            $invoice->addMediaFromString($attachment['content'])->usingName($attachment['name'])
                ->usingFileName(Str::uuid().'.bin')->withCustomProperties(['sha256' => $hash, 'source_file_id' => $file?->id])->toMediaCollection(self::COLLECTION);
        }
        $file?->update(['attachments_status' => 'ready', 'attachment_warnings' => $response['attachment_warnings'] ?? []]);
        $invoice->unsetRelation('media');
    }

    public function extract(InvoiceInboxItem $invoice, ?InvoiceInboxFile $file = null): int
    {
        $file ??= $invoice->primaryFile;
        abort_unless($file === null || $file->invoice_inbox_item_id === $invoice->id, 404);
        abort_unless(($file?->mime_type ?? $invoice->mime_type) === 'application/pdf', 422);
        $response = Http::connectTimeout(5)->timeout(70)->withOptions(['allow_redirects' => false])
            ->withToken((string) config('invoices.ocr_token'))->withBody(file_get_contents($file?->path() ?? $invoice->originalPath()), 'application/pdf')
            ->post(rtrim(config('invoices.ocr_url'), '/').'/attachments')->throw()->json();
        if (! is_array($response) || ! is_array($response['attachments'] ?? null)) {
            throw ValidationException::withMessages(['original' => __('The local PDF service returned no readable attachment list.')]);
        }
        $this->store($invoice, $response, $file);
        if ($file !== null) {
            return $invoice->media()->where('collection_name', self::COLLECTION)->where('custom_properties->source_file_id', $file->id)->count();
        }
        $data = $invoice->suggested_data ?? [];
        unset($data['_attachment_warnings']);
        if (! empty($response['attachment_warnings'])) {
            $data['_attachment_warnings'] = $response['attachment_warnings'];
        }
        $invoice->update(['suggested_data' => $data]);

        return $invoice->media()->where('collection_name', self::COLLECTION)->count();
    }

    public static function find(InvoiceInboxItem $invoice, int|string $mediaId): Media
    {
        Gate::authorize('view', $invoice);

        return $invoice->media()->where('collection_name', self::COLLECTION)->where('disk', 'invoice-inbox')->findOrFail($mediaId);
    }

    public static function path(InvoiceInboxItem $invoice, Media $media, bool $preview = false): string
    {
        $media = self::find($invoice, $media->getKey());
        $invoice->originalPath();
        $root = realpath(Storage::disk('invoice-inbox')->path(''));
        $path = realpath($media->getPath());
        abort_unless($root !== false && $path !== false && is_file($path) && str_starts_with($path, $root.DIRECTORY_SEPARATOR), 404);
        abort_unless(hash_equals((string) $media->getCustomProperty('sha256'), hash_file('sha256', $path)), 409);
        if ($preview) {
            abort_unless(DomainAttachments::previewType($media) !== null && (new \finfo(FILEINFO_MIME_TYPE))->file($path) === $media->mime_type, 415);
        }

        return $path;
    }

    public static function url(InvoiceInboxItem $invoice, Media $media, bool $preview = false): string
    {
        return route('infravo.invoices.attachment', ['invoice' => $invoice, 'media' => $media, 'mode' => $preview ? 'preview' : 'download']);
    }
}
