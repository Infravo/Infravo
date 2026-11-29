<?php

namespace App\Services\Vulnerabilities;

use Illuminate\Support\Carbon;
use Throwable;

/** Reads a CVE entry of the NVD API 2.0 into the columns of the `vulnerabilities` table. */
final class NvdRecord
{
    public const string CVE_PATTERN = '/^CVE-\d{4}-\d{4,}$/';

    /** Order of the CVSS versions: newest first. */
    private const array CVSS_METRICS = ['cvssMetricV40' => '4.0', 'cvssMetricV31' => '3.1', 'cvssMetricV30' => '3.0', 'cvssMetricV2' => '2.0'];

    /**
     * @param  array<mixed>  $cve
     * @return array{cve_id:string, description:?string, nvd_status:?string, cvss_score:?float, cvss_severity:?string, cvss_version:?string, cvss_vector:?string, cwes:list<string>, affected:list<array<string, mixed>>, published_at:?Carbon, nvd_modified_at:?Carbon}|null
     */
    public static function attributes(array $cve): ?array
    {
        $id = $cve['id'] ?? null;
        if (! is_string($id) || preg_match(self::CVE_PATTERN, $id) !== 1) {
            return null;
        }
        $affected = AffectedProducts::fromConfigurations($cve['configurations'] ?? null);

        return [
            'cve_id' => $id,
            'description' => self::description($cve['descriptions'] ?? null),
            'nvd_status' => is_string($cve['vulnStatus'] ?? null) ? mb_substr($cve['vulnStatus'], 0, 40) : null,
            ...self::cvss($cve['metrics'] ?? null),
            'cwes' => self::cwes($cve['weaknesses'] ?? null),
            'affected' => $affected !== [] ? $affected : AffectedProducts::fromNvdAffected($cve['affected'] ?? null),
            'published_at' => self::date($cve['published'] ?? null),
            'nvd_modified_at' => self::date($cve['lastModified'] ?? null),
        ];
    }

    /** @return array{cvss_score:?float, cvss_severity:?string, cvss_version:?string, cvss_vector:?string} */
    public static function cvss(mixed $metrics): array
    {
        $none = ['cvss_score' => null, 'cvss_severity' => null, 'cvss_version' => null, 'cvss_vector' => null];
        if (! is_array($metrics)) {
            return $none;
        }
        foreach (self::CVSS_METRICS as $key => $version) {
            $entries = is_array($metrics[$key] ?? null) ? array_values(array_filter($metrics[$key], 'is_array')) : [];
            usort($entries, fn (array $a, array $b): int => (($b['type'] ?? '') === 'Primary') <=> (($a['type'] ?? '') === 'Primary'));
            foreach ($entries as $entry) {
                $data = is_array($entry['cvssData'] ?? null) ? $entry['cvssData'] : [];
                if (is_numeric($data['baseScore'] ?? null)) {
                    return [
                        'cvss_score' => round(max(0.0, min(10.0, (float) $data['baseScore'])), 1),
                        'cvss_severity' => self::severity($data['baseSeverity'] ?? $entry['baseSeverity'] ?? null),
                        'cvss_version' => $version,
                        'cvss_vector' => is_string($data['vectorString'] ?? null) ? mb_substr($data['vectorString'], 0, 255) : null,
                    ];
                }
            }
        }

        return $none;
    }

    /** @return list<string> */
    public static function cwes(mixed $weaknesses): array
    {
        $cwes = [];
        foreach (is_array($weaknesses) ? $weaknesses : [] as $weakness) {
            foreach (is_array($weakness['description'] ?? null) ? $weakness['description'] : [] as $description) {
                if (is_string($description['value'] ?? null) && preg_match('/^CWE-\d+$/', $description['value']) === 1) {
                    $cwes[] = $description['value'];
                }
            }
        }

        return array_slice(array_values(array_unique($cwes)), 0, 20);
    }

    public static function severity(mixed $value): ?string
    {
        return is_string($value) && in_array(strtoupper($value), ['NONE', 'LOW', 'MEDIUM', 'HIGH', 'CRITICAL'], true) ? strtoupper($value) : null;
    }

    private static function description(mixed $descriptions): ?string
    {
        $fallback = null;
        foreach (is_array($descriptions) ? $descriptions : [] as $description) {
            if (! is_string($description['value'] ?? null) || trim($description['value']) === '') {
                continue;
            }
            if (($description['lang'] ?? null) === 'en') {
                return mb_substr(trim($description['value']), 0, 10000);
            }
            $fallback ??= mb_substr(trim($description['value']), 0, 10000);
        }

        return $fallback;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value, 'UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
