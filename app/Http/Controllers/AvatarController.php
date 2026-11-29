<?php

namespace App\Http\Controllers;

use App\Models\UserAvatar;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AvatarController extends Controller
{
    public function __invoke(int $user): BinaryFileResponse
    {
        $avatar = UserAvatar::query()->whereKey($user)->whereNotNull('path')->firstOrFail();
        $disk = Storage::disk('avatars');
        abort_unless($disk->exists($avatar->path), 404);

        return response()->file($disk->path($avatar->path), [
            'Content-Type' => mime_content_type($disk->path($avatar->path)) ?: 'image/jpeg', 'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'",
        ]);
    }
}
