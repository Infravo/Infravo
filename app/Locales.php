<?php

namespace App;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Number;

/**
 * Interface languages. English is the default; administrators can change the default under Settings and every
 * user can pick their own language in the profile. Date and number formats follow the active language.
 */
final class Locales
{
    public const string FALLBACK = 'en';

    /** @var array<string, string> */
    public const array SUPPORTED = ['en' => 'English', 'de' => 'Deutsch'];

    /** @var array<string, array{date: string, datetime: string, seconds: string, month: string}> */
    private const array FORMATS = [
        'en' => ['date' => 'j M Y', 'datetime' => 'j M Y, H:i', 'seconds' => 'j M Y, H:i:s', 'month' => 'F Y'],
        'de' => ['date' => 'd.m.Y', 'datetime' => 'd.m.Y H:i', 'seconds' => 'd.m.Y H:i:s', 'month' => 'F Y'],
    ];

    public static function default(): string
    {
        $locale = app(ApplicationSettings::class)->values()['default_locale'] ?? self::FALLBACK;

        return self::isSupported($locale) ? $locale : self::FALLBACK;
    }

    public static function for(?User $user): string
    {
        return $user !== null && self::isSupported($user->locale) ? $user->locale : self::default();
    }

    public static function isSupported(mixed $locale): bool
    {
        return is_string($locale) && array_key_exists($locale, self::SUPPORTED);
    }

    /** Activates a language for the rest of the request or job: translations, Carbon month names and number formats. */
    public static function use(string $locale): void
    {
        $locale = self::isSupported($locale) ? $locale : self::FALLBACK;
        app()->setLocale($locale);
        Carbon::setLocale($locale);
        CarbonImmutable::setLocale($locale);
        Number::useLocale($locale);
    }

    /**
     * Runs a callback in another language and restores the previous one afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(string $locale, Closure $callback): mixed
    {
        $previous = app()->getLocale();
        self::use($locale);
        try {
            return $callback();
        } finally {
            self::use($previous);
        }
    }

    public static function current(): string
    {
        $locale = app()->getLocale();

        return self::isSupported($locale) ? $locale : self::FALLBACK;
    }

    public static function dateFormat(): string
    {
        return self::FORMATS[self::current()]['date'];
    }

    public static function dateTimeFormat(): string
    {
        return self::FORMATS[self::current()]['datetime'];
    }

    public static function dateTimeSecondsFormat(): string
    {
        return self::FORMATS[self::current()]['seconds'];
    }

    public static function date(?CarbonInterface $date): string
    {
        return $date?->locale(self::current())->translatedFormat(self::dateFormat()) ?? '—';
    }

    public static function dateTime(?CarbonInterface $date): string
    {
        return $date?->locale(self::current())->translatedFormat(self::dateTimeFormat()) ?? '—';
    }

    public static function month(CarbonInterface $date): string
    {
        return $date->locale(self::current())->translatedFormat(self::FORMATS[self::current()]['month']);
    }

    /**
     * Translates the labels of a key => English label list, e.g. a model's status constant, for options and display.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $labels
     * @return array<TKey, string>
     */
    public static function labels(array $labels): array
    {
        return array_map(fn (string $label): string => __($label), $labels);
    }

    public static function number(int|float $value, int $decimals = 0): string
    {
        return (string) Number::format($value, precision: $decimals, locale: self::current());
    }
}
