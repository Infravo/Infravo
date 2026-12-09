<?php

namespace App\Services\Software;

/**
 * Intune reports the publisher of some apps as the subject of their code signing certificate, e.g.
 * "CN=Adobe Inc., OU=Acrobat DC, O=Adobe Inc., L=San Jose, S=California, C=US". This turns it into the manufacturer's name.
 */
class SoftwarePublisher
{
    /** Attributes holding the manufacturer, most reliable first: the organisation, then the certificate's common name. */
    private const array NAME_ATTRIBUTES = ['O', 'CN', 'OU'];

    /** Prefixes Apple puts in front of the developer's name in the common name of its signing certificates. */
    private const string APPLE_PREFIX = '/^(Developer ID Application|Developer ID Installer|Apple Development|Apple Distribution|Mac Developer|3rd Party Mac Developer Application):\s*/i';

    /** The manufacturer's name, null for a certificate subject without one; other publishers are only trimmed. */
    public static function name(?string $publisher): ?string
    {
        $publisher = trim((string) $publisher);
        if ($publisher === '') {
            return null;
        }
        $attributes = self::distinguishedName($publisher);
        if ($attributes === null) {
            return $publisher;
        }
        foreach (self::NAME_ATTRIBUTES as $attribute) {
            $name = self::clean($attributes[$attribute] ?? '');
            if ($name !== '') {
                return $name;
            }
        }

        return null;
    }

    /**
     * The attributes of an X.500 distinguished name (first value of each), or null when the text is not one.
     * Handles quoted values, backslash escapes and unescaped commas inside a value ("CN=Adobe Systems, Incorporated").
     *
     * @return array<string, string>|null
     */
    private static function distinguishedName(string $text): ?array
    {
        if (preg_match('/^(CN|O|OU|E|C|L|S|ST|DC)\s*=/i', $text) !== 1) {
            return null;
        }
        $parts = [];
        $current = '';
        $quoted = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $hex = substr($text, $i + 1, 2);
                if (ctype_xdigit($hex) && strlen($hex) === 2) {
                    $current .= chr((int) hexdec($hex));
                    $i += 2;
                } else {
                    $current .= $text[++$i];
                }
            } elseif ($char === '"') {
                $quoted = ! $quoted;
            } elseif (! $quoted && in_array($char, [',', ';'], true)) {
                $parts[] = $current;
                $current = '';
            } else {
                $current .= $char;
            }
        }
        $parts[] = $current;

        $attributes = [];
        $last = null;
        foreach ($parts as $part) {
            if (preg_match('/^\s*([A-Za-z][A-Za-z0-9-]*|\d+(?:\.\d+)+)\s*=(.*)$/s', $part, $match) === 1) {
                $key = strtoupper($match[1]);
                $last = isset($attributes[$key]) ? null : $key;
                $attributes[$key] ??= trim($match[2]);
            } elseif ($last !== null && trim($part) !== '') {
                $attributes[$last] .= ','.$part;
            }
        }

        return $attributes;
    }

    private static function clean(string $name): string
    {
        $name = preg_replace(self::APPLE_PREFIX, '', trim($name)) ?? $name;
        $name = preg_replace('/\s*\([A-Z0-9]{10}\)$/', '', $name) ?? $name;

        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }
}
