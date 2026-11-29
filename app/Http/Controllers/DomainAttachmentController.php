<?php

namespace App\Http\Controllers;

use App\DomainAttachments;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DomainAttachmentController extends Controller
{
    public function download(string $ownerType, string $owner, Media $media): BinaryFileResponse
    {
        $media = DomainAttachments::findForRecord(DomainAttachments::resolveOwner($ownerType, $owner), $media->getKey());

        return response()->download(DomainAttachments::path($media), DomainAttachments::filename($media), [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ])->setPrivate();
    }

    public function preview(string $ownerType, string $owner, Media $media): BinaryFileResponse
    {
        $media = DomainAttachments::findForRecord(DomainAttachments::resolveOwner($ownerType, $owner), $media->getKey());

        return response()->download(DomainAttachments::previewPath($media), DomainAttachments::filename($media), [
            'Content-Type' => $media->mime_type,
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'X-Frame-Options' => 'SAMEORIGIN', 'Content-Security-Policy' => "frame-ancestors 'self'",
        ], 'inline')->setPrivate();
    }

    public function __invoke(Media $media): BinaryFileResponse
    {
        $path = DomainAttachments::path($media);
        $owner = $media->model;
        abort_unless($owner !== null, 404);
        Gate::authorize('view', $owner);

        return response()->download($path, basename($media->file_name), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'])->setPrivate();
    }
}
