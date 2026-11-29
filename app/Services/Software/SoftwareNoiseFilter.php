<?php

namespace App\Services\Software;

class SoftwareNoiseFilter
{
    /** Intune also reports patches, drivers, language packs and runtime libraries, which are only noise for vulnerability alerts. */
    private const array PATTERNS = [
        '/^(security |cumulative |hotfix |servicing stack )?update for /i',
        '/\bKB\d{6,}\b/i',
        '/\b(language pack|language interface pack|sprachpaket|sprachpaket|speech pack)\b/i',
        '/\b(driver|treiber)s?\b/i',
        '/visual c\+\+ .*redistributable/i',
        '/^microsoft visual c\+\+ \d{4}/i',
        '/^windows (software development kit|sdk|driver kit|app certification kit)/i',
        '/^microsoft update health tools/i',
        '/^windows pc health check/i',
        '/^(realtek|intel\(r\)|nvidia|amd) .*(audio|chipset|graphics|management engine|bluetooth|wireless)/i',
    ];

    public function isNoise(string $name): bool
    {
        $name = trim($name);
        if ($name === '') {
            return true;
        }
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }
}
