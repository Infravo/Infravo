<?php

namespace App\Filament;

use App\DomainAccess;
use App\Models\User;
use App\TimelineWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

trait InteractsWithDeadlineTimeline
{
    #[Locked]
    public string $timelineZoom = 'year';

    #[Locked]
    public string $timelineAnchor = '';

    /** @return array{preference: string, title: string, singular: string, plural: string, legend: array<string, string>} */
    abstract protected function timelineConfig(): array;

    /** @return array<array{id: int, key: string, title: string, date: string, color: string, detail: string}> */
    abstract protected function timelineEvents(TimelineWindow $window): array;

    private function authorizeTimelineAccess(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && DomainAccess::canRead(static::getResource()::getModel(), $user), 403);

        return $user;
    }

    public function mountInteractsWithDeadlineTimeline(): void
    {
        $user = $this->authorizeTimelineAccess();
        $zoom = $user->fresh()->getAttributes()[$this->timelineConfig()['preference']] ?? null;
        $this->timelineZoom = array_key_exists($zoom ?? '', TimelineWindow::ZOOMS) ? $zoom : 'year';
        $this->timelineAnchor = CarbonImmutable::today('Europe/Berlin')->toDateString();
    }

    protected function timelineWindow(): TimelineWindow
    {
        return new TimelineWindow($this->timelineZoom, CarbonImmutable::parse($this->timelineAnchor, 'Europe/Berlin'));
    }

    public function changeTimelineZoom(mixed $zoom): void
    {
        $user = $this->authorizeTimelineAccess();
        $data = Validator::make(['timelineZoom' => $zoom], ['timelineZoom' => ['required', 'string', Rule::in(array_keys(TimelineWindow::ZOOMS))]], [
            'timelineZoom.in' => __('Please select year, half-year, quarter or month.'),
            'timelineZoom.string' => __('Please select a valid time scale.'),
            'timelineZoom.required' => __('Please select a time scale.'),
        ])->validate();
        User::query()->whereKey($user->id)->update([$this->timelineConfig()['preference'] => $data['timelineZoom']]);
        $this->timelineZoom = $data['timelineZoom'];
    }

    public function moveTimeline(mixed $direction): void
    {
        $this->authorizeTimelineAccess();
        Validator::make(['timelineDirection' => $direction], ['timelineDirection' => ['required', 'integer', Rule::in([-1, 1])]])->validate();
        $window = $this->timelineWindow();
        $anchor = $window->anchor->addMonthsNoOverflow((int) $direction * $window->months());
        abort_unless($anchor->year >= 1000 && $anchor->year <= 9999, 422);
        $this->timelineAnchor = $anchor->toDateString();
    }

    public function resetTimelineToToday(): void
    {
        $this->authorizeTimelineAccess();
        $this->timelineAnchor = CarbonImmutable::today('Europe/Berlin')->toDateString();
    }

    /** @return array<string, mixed> */
    public function getDeadlineTimeline(): array
    {
        $this->authorizeTimelineAccess();
        $config = $this->timelineConfig();
        $window = $this->timelineWindow();

        return [...$window->build($this->timelineEvents($window), $config['plural']), ...$config,
            'id' => $this->getId(), 'zoom' => $this->timelineZoom, 'anchor' => $this->timelineAnchor];
    }
}
