<?php

namespace App\Services\Vulnerabilities;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** The CISA catalog of vulnerabilities known to be exploited (Known Exploited Vulnerabilities). */
class KevCatalog
{
    public const string URL = 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json';

    public function __construct(private ExternalJson $http) {}

    /** @return array<string, array{vendor:string, product:string, name:?string, added_on:?string, due_on:?string, ransomware:bool, action:?string}> */
    public function entries(): array
    {
        return Cache::remember('vulnerabilities:kev', now()->addHours(6), function (): array {
            $body = $this->http->get(self::URL, [], 'The CISA KEV catalog');
            if (! isset($body['vulnerabilities']) || ! is_array($body['vulnerabilities'])) {
                throw new RuntimeException('The CISA KEV catalog returned an unexpected format.');
            }
            $entries = [];
            foreach ($body['vulnerabilities'] as $row) {
                if (! is_array($row) || ! is_string($row['cveID'] ?? null) || preg_match(NvdRecord::CVE_PATTERN, $row['cveID']) !== 1) {
                    continue;
                }
                $entries[$row['cveID']] = [
                    'vendor' => self::text($row['vendorProject'] ?? null, 120) ?? '',
                    'product' => self::text($row['product'] ?? null, 120) ?? '',
                    'name' => self::text($row['vulnerabilityName'] ?? null, 500),
                    'added_on' => self::date($row['dateAdded'] ?? null),
                    'due_on' => self::date($row['dueDate'] ?? null),
                    'ransomware' => is_string($row['knownRansomwareCampaignUse'] ?? null) && strcasecmp($row['knownRansomwareCampaignUse'], 'Known') === 0,
                    'action' => self::text($row['requiredAction'] ?? null, 2000),
                ];
            }

            return $entries;
        });
    }

    /** @return list<string> */
    public function cveIds(): array
    {
        return array_keys($this->entries());
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
