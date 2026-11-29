<?php

namespace App\Services\Vulnerabilities;

use RuntimeException;

/** Exploit probability for the next 30 days according to FIRST EPSS. */
class EpssClient
{
    public const string URL = 'https://api.first.org/data/v1/epss';

    private const int BATCH = 80;

    public function __construct(private ExternalJson $http) {}

    /**
     * @param  list<string>  $cves
     * @return array<string, array{epss: float, percentile: ?float}>
     */
    public function scores(array $cves): array
    {
        $scores = [];
        foreach (array_chunk(array_values(array_unique($cves)), self::BATCH) as $chunk) {
            $body = $this->http->get(self::URL, ['cve' => implode(',', $chunk)], 'The EPSS API', timeout: 20);
            if (! isset($body['data']) || ! is_array($body['data'])) {
                throw new RuntimeException('The EPSS API returned an unexpected format.');
            }
            foreach ($body['data'] as $row) {
                if (is_array($row) && is_string($row['cve'] ?? null) && is_numeric($row['epss'] ?? null)) {
                    $scores[$row['cve']] = [
                        'epss' => max(0.0, min(1.0, (float) $row['epss'])),
                        'percentile' => is_numeric($row['percentile'] ?? null) ? max(0.0, min(1.0, (float) $row['percentile'])) : null,
                    ];
                }
            }
        }

        return $scores;
    }
}
