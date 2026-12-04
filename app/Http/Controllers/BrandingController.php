<?php

namespace App\Http\Controllers;

use App\ApplicationSettings;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BrandingController extends Controller
{
    public function __invoke(string $filename): BinaryFileResponse
    {
        abort_unless(in_array($filename, array_intersect_key(app(ApplicationSettings::class)->values(), array_flip(ApplicationSettings::brandingFileKeys())), true), 404);
        $disk = Storage::disk('branding');
        abort_unless($disk->exists($filename), 404);

        return response()->file($disk->path($filename), [
            'Cache-Control' => 'public, max-age=86400, immutable',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'",
        ]);
    }
}
