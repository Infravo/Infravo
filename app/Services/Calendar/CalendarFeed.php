<?php

namespace App\Services\Calendar;

use App\ApplicationSettings;
use App\Models\User;
use App\Modules;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Str;

/**
 * Personal calendar subscription links. Only the SHA-256 checksum is stored; a new link replaces the old one.
 */
final class CalendarFeed
{
    public const int TOKEN_LENGTH = 48;

    public const int PAST_DAYS = 90;

    public const int FUTURE_DAYS = 365;

    public static function enabled(): bool
    {
        return (bool) app(ApplicationSettings::class)->values()['calendar_feed_enabled'] && Modules::enabled('calendar');
    }

    /** Creates and returns a new link; the previous link becomes invalid. */
    public static function issue(User $user): string
    {
        $token = Str::random(self::TOKEN_LENGTH);
        $replaced = $user->calendar_feed_token !== null;
        $user->forceFill(['calendar_feed_token' => hash('sha256', $token)])->saveQuietly();
        AuditTrail::record('calendar_feed.issued', $replaced ? 'Calendar subscription link renewed' : 'Calendar subscription link created',
            ['category' => 'authentication', 'actor' => $user, 'subject' => $user]);

        return self::url($token);
    }

    public static function revoke(User $user): void
    {
        $user->forceFill(['calendar_feed_token' => null])->saveQuietly();
        AuditTrail::record('calendar_feed.revoked', 'Calendar subscription link revoked', ['category' => 'authentication', 'actor' => $user, 'subject' => $user]);
    }

    public static function userFor(string $token): ?User
    {
        return strlen($token) === self::TOKEN_LENGTH ? User::query()->where('calendar_feed_token', hash('sha256', $token))->first() : null;
    }

    public static function url(string $token): string
    {
        return route('calendar.feed', ['token' => $token]);
    }
}
