<?php

namespace App;

use Illuminate\Validation\ValidationException;

final class Eur
{
    public const int MAX_CENTS = 9_999_999_999;

    public const string INPUT_PATTERN = '/\A\d{1,8}(?:[.,]\d{1,2})?\z/';

    public static function parse(mixed $value, string $field = 'amount_eur'): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = is_scalar($value) ? trim((string) $value) : '';
        if (preg_match(self::INPUT_PATTERN, $value) !== 1) {
            throw ValidationException::withMessages([$field => __('Please enter a EUR amount without thousands separators and with at most two decimal places.')]);
        }
        $parts = explode('.', str_replace(',', '.', $value));

        return ((int) $parts[0] * 100) + (int) str_pad($parts[1] ?? '', 2, '0');
    }

    public static function decimal(?int $cents): ?string
    {
        if ($cents === null) {
            return null;
        }

        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Format a hundredths-based quantity for display without superfluous decimals, e.g. 100 → "1", 150 → "1.5" (German: "1,5").
     */
    public static function quantity(int $hundredths): string
    {
        [$decimal, $thousands] = self::separators();
        $formatted = number_format($hundredths / 100, 2, $decimal, $thousands);

        return str_contains($formatted, $decimal) ? rtrim(rtrim($formatted, '0'), $decimal) : $formatted;
    }

    public static function format(?int $cents): string
    {
        if ($cents === null) {
            return '—';
        }
        [$decimal, $thousands] = self::separators();
        $amount = preg_replace('/(?<=\d)(?=(\d{3})+$)/', $thousands, (string) intdiv(abs($cents), 100)).$decimal.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
        $sign = $cents < 0 ? '−' : '';

        return Locales::current() === 'de' ? $sign.$amount.' €' : $sign.'€'.$amount;
    }

    /** @return array{0: string, 1: string} Decimal and thousands separator of the active language */
    private static function separators(): array
    {
        return Locales::current() === 'de' ? [',', '.'] : ['.', ','];
    }
}
