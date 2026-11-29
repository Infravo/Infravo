<?php

namespace App;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class TimelineWindow
{
    public const array ZOOMS = ['year' => 'Year', 'half' => 'Half-year', 'quarter' => 'Quarter', 'month' => 'Month'];

    public readonly CarbonImmutable $start;

    public readonly CarbonImmutable $end;

    public readonly string $label;

    public function __construct(public readonly string $zoom, public readonly CarbonImmutable $anchor)
    {
        if (! array_key_exists($zoom, self::ZOOMS)) {
            throw new InvalidArgumentException('Invalid timeline zoom.');
        }
        $date = CarbonImmutable::parse($anchor->setTimezone('Europe/Berlin')->format('Y-m-d'), 'Europe/Berlin');
        $this->start = match ($zoom) {
            'year' => $date->startOfYear(),
            'half' => $date->startOfYear()->addMonths($date->month > 6 ? 6 : 0),
            'quarter' => $date->startOfQuarter(),
            'month' => $date->startOfMonth(),
        };
        $this->end = $this->start->addMonths($this->months())->subDay();
        $this->label = match ($zoom) {
            'year' => (string) $this->start->year,
            'half' => $this->start->month === 1 ? __('First half of :year', ['year' => $this->start->year]) : __('Second half of :year', ['year' => $this->start->year]),
            'quarter' => __('Q:quarter :year', ['quarter' => $this->start->quarter, 'year' => $this->start->year]),
            'month' => $this->start->locale(Locales::current())->translatedFormat('F Y'),
        };
    }

    public function months(): int
    {
        return match ($this->zoom) {
            'year' => 12, 'half' => 6, 'quarter' => 3, 'month' => 1,
        };
    }

    public function contains(string $date): bool
    {
        return $date >= $this->start->toDateString() && $date <= $this->end->toDateString();
    }

    public function position(string $date): float
    {
        $day = CarbonImmutable::parse($date, 'Europe/Berlin')->dayOfYear;

        return round(($day - $this->start->dayOfYear) / ($this->end->dayOfYear - $this->start->dayOfYear) * 100, 5);
    }

    /** @return array<array{label: string, position: float}> */
    public function markers(): array
    {
        $dates = [];
        if (in_array($this->zoom, ['year', 'half'], true)) {
            for ($month = 0; $month < $this->months(); $month++) {
                $date = $this->start->addMonths($month);
                $dates[] = ['label' => $date->locale(Locales::current())->translatedFormat('M'), 'position' => $this->position($date->toDateString())];
            }

            return $dates;
        }
        $step = $this->zoom === 'quarter' ? 7 : 5;
        for ($date = $this->start; $date <= $this->end; $date = $date->addDays($step)) {
            $dates[] = ['label' => $date->locale(Locales::current())->translatedFormat($this->markerFormat()), 'position' => $this->position($date->toDateString())];
        }
        if ($dates[array_key_last($dates)]['position'] !== 100.0) {
            $dates[] = ['label' => $this->end->locale(Locales::current())->translatedFormat($this->markerFormat()), 'position' => 100.0];
        }

        return $dates;
    }

    /** Day markers: day and month for quarters, the day alone for months, in the order of the active language. */
    private function markerFormat(): string
    {
        if (Locales::current() === 'de') {
            return $this->zoom === 'quarter' ? 'd.m.' : 'd.';
        }

        return $this->zoom === 'quarter' ? 'j M' : 'j';
    }

    /**
     * @param  array<array{id: int, key: string, title: string, date: string, color: string, detail: string}>  $events
     * @return array{year: int, label: string, today: ?float, todayDate: string, count: int, markers: array<array{label: string, position: float}>, groups: array<array{date: string, position: float, label: string, items: array<array{id: int, key: string, title: string, date: string, color: string, detail: string, label: string}>}>}
     */
    public function build(array $events, string $plural): array
    {
        $events = array_values(array_filter($events, fn (array $event): bool => $this->contains($event['date'])));
        usort($events, fn (array $first, array $second): int => [$first['date'], $first['id'], $first['key']] <=> [$second['date'], $second['id'], $second['key']]);
        $groups = [];
        $anchorDay = null;
        $groupDays = (int) ceil(($this->end->dayOfYear - $this->start->dayOfYear) * 28 / 1088);
        foreach ($events as $event) {
            $date = CarbonImmutable::parse($event['date'], 'Europe/Berlin');
            if ($anchorDay === null || $date->dayOfYear - $anchorDay >= $groupDays) {
                $anchorDay = $date->dayOfYear;
                $groups[] = ['date' => $event['date'], 'position' => $this->position($event['date']), 'label' => '', 'items' => []];
            }
            $event['date'] = $date->format(Locales::dateFormat());
            $event['label'] = $event['title'].' · '.$event['date'].' · '.$event['detail'];
            $groups[array_key_last($groups)]['items'][] = $event;
        }
        foreach ($groups as $index => $group) {
            $items = $group['items'];
            $groups[$index]['label'] = count($items) === 1 ? $items[0]['label']
                : count($items).' '.$plural.' · '.$items[0]['date'].' – '.$items[array_key_last($items)]['date'];
        }
        $today = CarbonImmutable::today('Europe/Berlin')->toDateString();

        return ['year' => $this->start->year, 'label' => $this->label, 'today' => $this->contains($today) ? $this->position($today) : null,
            'todayDate' => CarbonImmutable::parse($today, 'Europe/Berlin')->format(Locales::dateFormat()),
            'count' => count($events), 'markers' => $this->markers(), 'groups' => $groups];
    }
}
