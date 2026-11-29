<?php

namespace App;

use App\Models\IpAddress;
use App\Models\JobTitle;
use App\Models\OperationsRecord;
use App\Models\Subnet;
use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use LaBoiteACode\FilamentActivityTimeline\Contracts\ActivitySource;
use LaBoiteACode\FilamentActivityTimeline\Data\TimelineEntry;
use LaBoiteACode\FilamentActivityTimeline\Data\TimelineResult;
use LaBoiteACode\FilamentActivityTimeline\Sources\SpatieActivitySource;
use Spatie\Activitylog\Models\Activity;

final class Spatie5ActivitySource implements ActivitySource
{
    private ?Model $record = null;

    public function __construct(private SpatieActivitySource $source) {}

    public function forRecord(Model $record): static
    {
        $clone = clone $this;
        $clone->record = $record;
        $clone->source = $this->source->forRecord($record);

        return $clone;
    }

    public function events(array $events): static
    {
        $clone = clone $this;
        $clone->source = $this->source->events($events);

        return $clone;
    }

    public function latestFirst(bool $condition = true): static
    {
        $clone = clone $this;
        $clone->source = $this->source->latestFirst($condition);

        return $clone;
    }

    public function paginate(int $perPage, ?string $cursor = null): TimelineResult
    {
        if ($this->record instanceof JobTitle || $this->record instanceof Subnet || $this->record instanceof IpAddress || $this->record instanceof OperationsRecord || $this->record instanceof SupportTicket) {
            Gate::authorize('view', $this->record);
        }

        $page = $this->source->paginate($perPage, $cursor);

        if ($page->isEmpty()) {
            return $page;
        }

        /** @var class-string<Activity> $activityModel */
        $activityModel = config('activitylog.activity_model') ?? Activity::class;
        $activities = $activityModel::query()
            ->whereKey(array_map(fn (TimelineEntry $entry): string|int => $entry->id, $page->entries))
            ->get([(new $activityModel)->getKeyName(), 'attribute_changes'])
            ->keyBy(fn (Model $activity): string|int => $activity->getKey());

        $entries = array_map(
            fn (TimelineEntry $entry): TimelineEntry => $this->withChanges(
                $entry,
                $activities->get($entry->id)?->getAttribute('attribute_changes')?->toArray() ?? [],
            ),
            $page->entries,
        );

        return new TimelineResult(
            entries: $entries,
            hasMore: $page->hasMore,
            nextCursor: $page->nextCursor,
            total: $page->total,
        );
    }

    /**
     * Spatie 5 stores field changes separately from custom event properties.
     * Merge them only in the timeline's read model, preserving the stored log.
     *
     * @param  array<string, mixed>  $changes
     */
    private function withChanges(TimelineEntry $entry, array $changes): TimelineEntry
    {
        if ($changes === []) {
            return $entry;
        }

        return new TimelineEntry(
            id: $entry->id,
            event: $entry->event,
            title: $entry->title,
            description: $entry->description,
            causer: $entry->causer,
            subject: $entry->subject,
            subjectType: $entry->subjectType,
            subjectId: $entry->subjectId,
            properties: array_replace($entry->properties, $changes),
            occurredAt: $entry->occurredAt,
            batchUuid: $entry->batchUuid,
            icon: $entry->icon,
            color: $entry->color,
        );
    }
}
