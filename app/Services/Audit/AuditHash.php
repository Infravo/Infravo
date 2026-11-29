<?php

namespace App\Services\Audit;

/** Computes the hash chain: every entry contains an HMAC over its content and the hash of its predecessor. */
final class AuditHash
{
    public const string GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /** @param array<string, mixed> $row */
    public static function compute(array $row): string
    {
        $nullable = fn (string $key): ?string => ($row[$key] ?? null) === null ? null : (string) $row[$key];
        $payload = json_encode([
            (int) $row['seq'], (string) $row['prev_hash'], (string) $row['occurred_at'], (string) $row['event'], (string) $row['category'], (string) $row['severity'],
            ($row['actor_id'] ?? null) === null ? null : (int) $row['actor_id'], $nullable('actor_name'), $nullable('actor_email'), $nullable('ip_address'), $nullable('user_agent'),
            $nullable('subject_type'), $nullable('subject_id'), $nullable('subject_label'), (string) $row['description'], $nullable('properties'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $payload, self::key());
    }

    /** @param array<mixed> $data */
    public static function canonicalJson(array $data): string
    {
        return json_encode(self::sorted($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
    }

    private static function key(): string
    {
        $key = config('audit.hmac_key');

        return filled($key) ? (string) $key : hash_hmac('sha256', 'infravo-audit-v1', (string) config('app.key'));
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function sorted(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sorted($value);
            }
        }
        if (! array_is_list($data)) {
            ksort($data);
        }

        return $data;
    }
}
