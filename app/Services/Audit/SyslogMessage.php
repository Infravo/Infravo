<?php

namespace App\Services\Audit;

use Carbon\CarbonImmutable;

/** Formats an audit entry as a syslog line (RFC 3164 or RFC 5424) with a JSON payload that Wazuh and other SIEMs evaluate directly. */
final class SyslogMessage
{
    private const int FACILITY_LOCAL0 = 16;

    public const string APP = 'infravo';

    /** @param array<string, mixed> $row */
    public static function format(array $row, string $format, string $host): string
    {
        $severity = AuditTrail::SEVERITIES[$row['severity']] ?? 6;
        $priority = self::FACILITY_LOCAL0 * 8 + $severity;
        $time = CarbonImmutable::parse($row['occurred_at'], 'UTC');
        $json = json_encode(self::payload($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        $host = preg_replace('/[^\x21-\x7E]/', '-', $host) ?: '-';

        return $format === 'rfc5424'
            ? sprintf('<%d>1 %s %s %s - %s - %s', $priority, $time->format('Y-m-d\TH:i:s.u\Z'), $host, self::APP, preg_replace('/[^\x21-\x7E]/', '-', (string) $row['event']), $json)
            : sprintf('<%d>%s %s %s[1]: %s', $priority, $time->format('M j H:i:s'), $host, self::APP, $json);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function payload(array $row): array
    {
        return array_filter([
            'app' => self::APP, 'seq' => (int) $row['seq'], 'timestamp' => CarbonImmutable::parse($row['occurred_at'], 'UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'event' => $row['event'], 'category' => $row['category'], 'severity' => $row['severity'], 'description' => $row['description'],
            'actor' => array_filter(['id' => $row['actor_id'] === null ? null : (int) $row['actor_id'], 'name' => $row['actor_name'], 'email' => $row['actor_email']], fn (mixed $value): bool => $value !== null) ?: null,
            'srcip' => $row['ip_address'], 'user_agent' => $row['user_agent'],
            'subject' => array_filter(['type' => $row['subject_type'], 'id' => $row['subject_id'], 'label' => $row['subject_label']], fn (mixed $value): bool => $value !== null) ?: null,
            'details' => $row['properties'] === null ? null : json_decode((string) $row['properties'], true),
            'prev_hash' => $row['prev_hash'], 'hash' => $row['hash'],
        ], fn (mixed $value): bool => $value !== null);
    }
}
