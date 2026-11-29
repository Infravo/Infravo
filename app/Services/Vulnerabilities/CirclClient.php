<?php

namespace App\Services\Vulnerabilities;

use RuntimeException;

/** Adds vendor data, CWE and CVSS from CIRCL Vulnerability-Lookup while the NVD has not yet analysed a CVE. */
class CirclClient
{
    public const string BULK_URL = 'https://vulnerability.circl.lu/api/vulnerability/bulk';

    public const int BATCH = 100;

    public function __construct(private ExternalJson $http) {}

    /**
     * @param  list<string>  $cves  at most 100
     * @return array<string, array{affected:list<array<string, mixed>>, cwes:list<string>, cvss:array{cvss_score:?float, cvss_severity:?string, cvss_version:?string, cvss_vector:?string}}>
     */
    public function lookup(array $cves): array
    {
        if ($cves === []) {
            return [];
        }
        $body = $this->http->post(self::BULK_URL, ['ids' => array_slice(array_values($cves), 0, self::BATCH)], 'CIRCL Vulnerability-Lookup');
        if (! isset($body['data']) || ! is_array($body['data'])) {
            throw new RuntimeException('CIRCL Vulnerability-Lookup returned an unexpected format.');
        }
        $records = [];
        foreach ($body['data'] as $row) {
            $record = is_array($row) && is_array($row['vulnerability'] ?? null) ? $row['vulnerability'] : null;
            $id = $record['cveMetadata']['cveId'] ?? null;
            if ($record === null || ! is_string($id) || preg_match(NvdRecord::CVE_PATTERN, $id) !== 1) {
                continue;
            }
            $containers = [is_array($record['containers']['cna'] ?? null) ? $record['containers']['cna'] : [],
                ...array_values(array_filter(is_array($record['containers']['adp'] ?? null) ? $record['containers']['adp'] : [], 'is_array'))];
            $records[$id] = [
                'affected' => AffectedProducts::fromCveRecord($containers[0]['affected'] ?? null),
                'cwes' => self::cwes($containers),
                'cvss' => self::cvss($containers),
            ];
        }

        return $records;
    }

    /**
     * @param  list<array<mixed>>  $containers
     * @return list<string>
     */
    private static function cwes(array $containers): array
    {
        $cwes = [];
        foreach ($containers as $container) {
            foreach (is_array($container['problemTypes'] ?? null) ? $container['problemTypes'] : [] as $problem) {
                foreach (is_array($problem['descriptions'] ?? null) ? $problem['descriptions'] : [] as $description) {
                    if (is_string($description['cweId'] ?? null) && preg_match('/^CWE-\d+$/', $description['cweId']) === 1) {
                        $cwes[] = $description['cweId'];
                    }
                }
            }
        }

        return array_slice(array_values(array_unique($cwes)), 0, 20);
    }

    /**
     * @param  list<array<mixed>>  $containers
     * @return array{cvss_score:?float, cvss_severity:?string, cvss_version:?string, cvss_vector:?string}
     */
    private static function cvss(array $containers): array
    {
        foreach (['cvssV4_0' => '4.0', 'cvssV3_1' => '3.1', 'cvssV3_0' => '3.0'] as $key => $version) {
            foreach ($containers as $container) {
                foreach (is_array($container['metrics'] ?? null) ? $container['metrics'] : [] as $metric) {
                    $data = is_array($metric[$key] ?? null) ? $metric[$key] : null;
                    if ($data !== null && is_numeric($data['baseScore'] ?? null)) {
                        return ['cvss_score' => round(max(0.0, min(10.0, (float) $data['baseScore'])), 1), 'cvss_severity' => NvdRecord::severity($data['baseSeverity'] ?? null),
                            'cvss_version' => $version, 'cvss_vector' => is_string($data['vectorString'] ?? null) ? mb_substr($data['vectorString'], 0, 255) : null];
                    }
                }
            }
        }

        return ['cvss_score' => null, 'cvss_severity' => null, 'cvss_version' => null, 'cvss_vector' => null];
    }
}
