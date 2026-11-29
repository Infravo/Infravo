<?php

namespace App\Http\Controllers;

use App\DomainAttachments;
use App\InvoiceAttachments;
use App\Models\InvoiceInboxFile;
use App\Models\InvoiceInboxItem;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InvoiceInboxController extends Controller
{
    public function message(InvoiceInboxItem $invoice): BinaryFileResponse
    {
        Gate::authorize('view', $invoice);

        return response()->download($invoice->emailPath(), __('E-mail message.eml'), [
            'Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ])->setPrivate();
    }

    public function file(InvoiceInboxItem $invoice, InvoiceInboxFile $file, string $mode = 'download'): BinaryFileResponse
    {
        Gate::authorize('view', $invoice);
        abort_unless($file->invoice_inbox_item_id === $invoice->id, 404);
        $path = $file->path();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($mode === 'preview') {
            abort_unless(in_array($mime, ['application/pdf', 'image/png', 'image/jpeg'], true), 415);
        }

        return response()->download($path, $file->original_filename, [
            'Content-Type' => $mode === 'preview' ? $mime : 'application/octet-stream',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Frame-Options' => 'SAMEORIGIN',
        ], $mode === 'preview' ? 'inline' : 'attachment')->setPrivate();
    }

    public function attachment(InvoiceInboxItem $invoice, Media $media, string $mode = 'download'): BinaryFileResponse
    {
        $path = InvoiceAttachments::path($invoice, $media, preview: $mode === 'preview');

        return response()->download($path, DomainAttachments::filename($media), [
            'Content-Type' => $mode === 'preview' ? $media->mime_type : 'application/octet-stream',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Frame-Options' => 'SAMEORIGIN',
        ], $mode === 'preview' ? 'inline' : 'attachment')->setPrivate();
    }

    public function __invoke(InvoiceInboxItem $invoice, string $mode = 'download'): BinaryFileResponse
    {
        Gate::authorize('view', $invoice);
        $path = $invoice->originalPath();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $inline = $mode === 'preview' && in_array($mime, ['application/pdf', 'image/png', 'image/jpeg'], true);

        return response()->file($path, ['Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"])
            ->setContentDisposition($inline ? 'inline' : 'attachment', $invoice->original_filename)->setPrivate();
    }
}
