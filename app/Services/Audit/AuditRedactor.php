<?php

namespace App\Services\Audit;

/** Removes credentials from event data before it reaches the audit log or the SIEM. */
final class AuditRedactor
{
    private const string SENSITIVE = '/password|passwort|secret|token|api[_-]?key|credential|remember|private[_-]?key|otp|two_factor/i';

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key) === 1) {
                $data[$key] = '[verborgen]';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }

        return $data;
    }
}
