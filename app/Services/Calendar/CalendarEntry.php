<?php

namespace App\Services\Calendar;

/** A calendar entry: an own event or a deadline from another area. */
final readonly class CalendarEntry
{
    public function __construct(
        public string $key,
        public string $source,
        public string $kind,
        public string $title,
        public ?string $subtitle,
        public string $date,
        public ?string $endDate = null,
        public ?string $startTime = null,
        public ?string $endTime = null,
        public ?string $url = null,
        public bool $overdue = false,
        public ?int $eventId = null,
    ) {}

    public function lastDate(): string
    {
        return $this->endDate ?? $this->date;
    }

    public function isAllDay(): bool
    {
        return $this->startTime === null;
    }

    public function tone(): string
    {
        return CalendarSources::SOURCES[$this->source]['tone'];
    }
}
