<?php

namespace App\Services\Calendar;

use App\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Writes calendar entries as iCalendar (RFC 5545) for calendar subscriptions in Outlook and others.
 * All-day entries are written as dates, events with times in UTC.
 */
final class IcsCalendar
{
    /** @param list<CalendarEntry> $entries */
    public static function render(string $name, array $entries, string $host): string
    {
        $stamp = CarbonImmutable::now('UTC')->format('Ymd\THis\Z');
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Infravo//Calendar//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::text($name), 'X-WR-TIMEZONE:'.LocalDate::timezone(), 'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H'];
        foreach ($entries as $entry) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.$entry->key.'@'.$host;
            $lines[] = 'DTSTAMP:'.$stamp;
            foreach (self::period($entry) as $line) {
                $lines[] = $line;
            }
            $lines[] = 'SUMMARY:'.self::text($entry->eventId === null ? __(':kind: :title', ['kind' => $entry->kind, 'title' => $entry->title]) : $entry->title);
            $lines[] = 'DESCRIPTION:'.self::text(implode("\n", array_filter([$entry->kind, $entry->subtitle, $entry->url])));
            if ($entry->url !== null) {
                $lines[] = 'URL:'.$entry->url;
            }
            $lines[] = 'TRANSP:'.($entry->eventId === null ? 'TRANSPARENT' : 'OPAQUE');
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    /** @return list<string> */
    private static function period(CalendarEntry $entry): array
    {
        if ($entry->isAllDay()) {
            return ['DTSTART;VALUE=DATE:'.str_replace('-', '', $entry->date),
                'DTEND;VALUE=DATE:'.CarbonImmutable::parse($entry->lastDate())->addDay()->format('Ymd')];
        }
        $start = self::utc($entry->date, $entry->startTime);
        $end = $entry->endTime !== null ? self::utc($entry->lastDate(), $entry->endTime) : $start->addHour();

        return ['DTSTART:'.$start->format('Ymd\THis\Z'), 'DTEND:'.$end->format('Ymd\THis\Z')];
    }

    private static function utc(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' '.$time, LocalDate::timezone())->utc();
    }

    /** Escapes text according to RFC 5545: backslash, comma, semicolon and line breaks. */
    public static function text(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $value);
    }

    /** Folds lines after 75 octets without splitting UTF-8 characters. */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $parts = [];
        $current = '';
        foreach (mb_str_split($line) as $character) {
            if (strlen($current) + strlen($character) > ($parts === [] ? 75 : 74)) {
                $parts[] = $current;
                $current = '';
            }
            $current .= $character;
        }
        $parts[] = $current;

        return implode("\r\n ", $parts);
    }
}
