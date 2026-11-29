<?php

namespace App\Filament;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** Generates default avatars with initials locally as SVG, without an external service (important for self-hosting and privacy). */
class InitialsAvatarProvider implements AvatarProvider
{
    private const array COLORS = ['#2563eb', '#0891b2', '#059669', '#7c3aed', '#c026d3', '#e11d48', '#d97706', '#475569'];

    public function get(Model|Authenticatable $record): string
    {
        $name = trim(Filament::getNameForDefaultAvatar($record));
        $initials = collect(preg_split('/\s+/u', $name) ?: [])
            ->map(fn (string $part): string => mb_substr((string) preg_replace('/^[^\p{L}\p{N}]+/u', '', $part), 0, 1))
            ->filter()->take(2)->join('');
        $initials = mb_strtoupper($initials === '' ? '?' : $initials);
        $color = self::COLORS[abs(crc32($name)) % count(self::COLORS)];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="'.$color.'"/>'
            .'<text x="32" y="32" dy=".35em" text-anchor="middle" font-family="Inter,Arial,sans-serif" font-size="26" font-weight="600" fill="#fff">'
            .htmlspecialchars($initials, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
