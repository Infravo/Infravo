<?php

namespace App;

use Carbon\CarbonImmutable;

/**
 * Calendar date of the organization. Timestamps are stored in UTC, but "today" follows the
 * local time (config infravo.timezone). Like stored date values, the result is at midnight of the app time zone.
 */
final class LocalDate
{
    public static function timezone(): string
    {
        return (string) config('infravo.timezone');
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(self::timezone())->toDateString());
    }

    public static function year(): int
    {
        return CarbonImmutable::now(self::timezone())->year;
    }
}
