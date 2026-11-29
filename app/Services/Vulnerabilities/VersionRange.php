<?php

namespace App\Services\Vulnerabilities;

/** Checks installed versions against the affected version ranges of a CVE. */
final class VersionRange
{
    public const string AFFECTED = 'affected';

    public const string UNKNOWN = 'unknown';

    /**
     * `affected` if an installed version is in a range; `unknown` if ranges or versions are missing
     * or cannot be compared; `null` if all known versions are outside.
     *
     * @param  list<array<string, string>>  $ranges
     * @param  list<string>  $installed
     */
    public static function status(array $ranges, array $installed): ?string
    {
        $versions = array_values(array_unique(array_filter(array_map(self::normalize(...), $installed))));
        if ($ranges === [] || $versions === []) {
            return self::UNKNOWN;
        }
        $unknown = array_filter($installed, fn (string $version): bool => self::normalize($version) === null) !== [];
        foreach ($ranges as $range) {
            foreach ($versions as $version) {
                $result = self::contains($range, $version);
                if ($result === true) {
                    return self::AFFECTED;
                }
                $unknown = $unknown || $result === null;
            }
        }

        return $unknown ? self::UNKNOWN : null;
    }

    /** @param array<string, string> $range */
    private static function contains(array $range, string $version): ?bool
    {
        $checks = ['version' => '==', 'start_including' => '>=', 'start_excluding' => '>', 'end_including' => '<=', 'end_excluding' => '<'];
        $checked = false;
        foreach ($checks as $key => $operator) {
            if (! isset($range[$key])) {
                continue;
            }
            $bound = self::normalize($range[$key]);
            if ($bound === null) {
                return null;
            }
            if (! version_compare(self::pad($version, $bound), self::pad($bound, $version), $operator)) {
                return false;
            }
            $checked = true;
        }

        return $checked ? true : null;
    }

    /** The leading numeric version, e.g. "125.0.6422.142" from "125.0.6422.142 (x64)". */
    private static function normalize(string $version): ?string
    {
        return preg_match('/\d+(?:\.\d+)*/', $version, $match) === 1 ? $match[0] : null;
    }

    /** Pads the number of parts so that 1.2 and 1.2.0 count as equal. */
    private static function pad(string $version, string $other): string
    {
        $missing = substr_count($other, '.') - substr_count($version, '.');

        return $missing > 0 ? $version.str_repeat('.0', $missing) : $version;
    }
}
