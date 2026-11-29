<?php

namespace App\Services\Directory;

use Carbon\CarbonImmutable;

/** Maps an entry from ldap_get_entries() to the application's fields. */
final class LdapEntry
{
    public const array ATTRIBUTES = ['objectGUID', 'sAMAccountName', 'userPrincipalName', 'mail', 'displayName', 'givenName', 'sn', 'department', 'title', 'distinguishedName', 'userAccountControl', 'accountExpires', 'whenCreated', 'lastLogonTimestamp'];

    private const int ACCOUNT_DISABLED = 0x2;

    /** @param array<string|int, mixed> $entry
     * @return array{guid:string, sam:?string, upn:?string, email:?string, display_name:string, department:?string, job_title:?string, dn:string, enabled:bool, expires_at:?CarbonImmutable, created_at:?CarbonImmutable, last_logon_at:?CarbonImmutable}|null */
    public static function normalize(array $entry): ?array
    {
        $guid = isset($entry['objectguid'][0]) ? self::guid((string) $entry['objectguid'][0]) : null;
        $dn = self::value($entry, 'distinguishedname') ?? (is_string($entry['dn'] ?? null) ? $entry['dn'] : null);
        if ($guid === null || $dn === null) {
            return null;
        }
        $sam = self::value($entry, 'samaccountname');
        $name = self::value($entry, 'displayname') ?? trim((string) self::value($entry, 'givenname').' '.(string) self::value($entry, 'sn')) ?: ($sam ?? $dn);
        $control = (int) (self::value($entry, 'useraccountcontrol') ?? 0);

        return [
            'guid' => $guid, 'sam' => $sam, 'upn' => self::value($entry, 'userprincipalname'), 'email' => self::value($entry, 'mail'),
            'display_name' => mb_substr($name, 0, 255), 'department' => self::value($entry, 'department'), 'job_title' => self::value($entry, 'title'), 'dn' => $dn,
            'enabled' => ($control & self::ACCOUNT_DISABLED) === 0,
            'expires_at' => self::fileTime(self::value($entry, 'accountexpires')), 'created_at' => self::generalizedTime(self::value($entry, 'whencreated')),
            'last_logon_at' => self::fileTime(self::value($entry, 'lastlogontimestamp')),
        ];
    }

    /** Converts the 16 bytes of objectGUID into the usual notation. */
    public static function guid(string $binary): ?string
    {
        if (strlen($binary) !== 16) {
            return null;
        }
        $parts = unpack('Va/vb/vc/H4d/H12e', $binary);

        return sprintf('%08x-%04x-%04x-%s-%s', $parts['a'], $parts['b'], $parts['c'], $parts['d'], $parts['e']);
    }

    /** FILETIME (100 ns steps since 1601); 0 and the maximum value mean "never". */
    public static function fileTime(?string $value): ?CarbonImmutable
    {
        if ($value === null || ! ctype_digit($value) || $value === '0' || $value === '9223372036854775807') {
            return null;
        }
        $seconds = intdiv((int) $value, 10_000_000) - 11_644_473_600;

        return $seconds > 0 ? CarbonImmutable::createFromTimestampUTC($seconds) : null;
    }

    public static function generalizedTime(?string $value): ?CarbonImmutable
    {
        if ($value === null || preg_match('/^(\d{14})/', $value, $match) !== 1) {
            return null;
        }

        return CarbonImmutable::createFromFormat('YmdHis', $match[1], 'UTC') ?: null;
    }

    /** @param array<string|int, mixed> $entry */
    private static function value(array $entry, string $attribute): ?string
    {
        $value = $entry[$attribute][0] ?? null;
        $text = is_string($value) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '') : '';

        return $text === '' ? null : mb_substr($text, 0, 1000);
    }
}
