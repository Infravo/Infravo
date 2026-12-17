<?php

namespace App\Filament\Pages;

use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Resources\CalendarEvents\Schemas\CalendarEventForm;
use App\LocalDate;
use App\Locales;
use App\Models\CalendarEvent;
use App\Models\User;
use App\Modules;
use App\Services\Calendar\CalendarEntry;
use App\Services\Calendar\CalendarFeed;
use App\Services\Calendar\CalendarSources;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;

/**
 * Calendar with own events and every deadline the user may see, as a month grid or an event list.
 */
class Calendar extends Page
{
    public const array VIEWS = ['month' => 'Month', 'list' => 'List'];

    /** Days the list view shows from the selected day. */
    public const int LIST_DAYS = 42;

    /** Entries per day in the month grid; further ones are in the day's list. */
    public const int DAY_LIMIT = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'calendar';

    protected string $view = 'filament.pages.calendar';

    #[Url(as: 'view')]
    public string $view_mode = 'month';

    /** Displayed month (Y-m) or first day of the list (Y-m-d). */
    #[Url]
    public string $date = '';

    /** Subscription link just created; shown only once. */
    #[Locked]
    public ?string $feedUrl = null;

    /** @var list<string> Selected sources; empty means all. */
    #[Url]
    public array $sources = [];

    public static function getNavigationLabel(): string
    {
        return __('Calendar');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Calendar');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && Modules::enabled('calendar') && CalendarSources::available($user) !== [];
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->normalize();
    }

    public function updated(): void
    {
        $this->normalize();
    }

    /** Values from the URL are user input: unknown values are reset to valid defaults. */
    private function normalize(): void
    {
        $this->view_mode = array_key_exists($this->view_mode, self::VIEWS) ? $this->view_mode : 'month';
        $this->date = $this->anchor()->toDateString();
        $available = CalendarSources::available($this->user());
        $this->sources = array_values(array_intersect(array_map('strval', array_filter($this->sources, 'is_string')), $available));
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function anchor(): CarbonImmutable
    {
        try {
            $date = preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $this->date) === 1 ? CarbonImmutable::parse(strlen($this->date) === 7 ? $this->date.'-01' : $this->date) : LocalDate::today();
        } catch (Throwable) {
            $date = LocalDate::today();
        }

        return $date->year < 1000 || $date->year > 9999 ? LocalDate::today() : $date;
    }

    public function move(int $direction): void
    {
        $step = $direction < 0 ? -1 : 1;
        $anchor = $this->anchor();
        $this->date = ($this->view_mode === 'month' ? $anchor->startOfMonth()->addMonths($step) : $anchor->addDays($step * self::LIST_DAYS))->toDateString();
        $this->normalize();
    }

    public function goToToday(): void
    {
        $this->date = LocalDate::today()->toDateString();
    }

    public function switchView(string $view): void
    {
        $this->view_mode = $view;
        if ($view === 'list' && $this->anchor()->isSameMonth(LocalDate::today())) {
            $this->date = LocalDate::today()->toDateString();
        }
        $this->normalize();
    }

    /** Jumps from the month grid to the day's list, e.g. via "+2 more". */
    public function showDay(string $date): void
    {
        $this->date = $date;
        $this->view_mode = 'list';
        $this->normalize();
    }

    /** @return array{start: CarbonImmutable, end: CarbonImmutable} */
    private function range(): array
    {
        $anchor = $this->anchor();
        if ($this->view_mode === 'month') {
            $start = $anchor->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY);

            return ['start' => $start, 'end' => $start->addDays(41)];
        }

        return ['start' => $anchor, 'end' => $anchor->addDays(self::LIST_DAYS - 1)];
    }

    /** @return array<string, list<CalendarEntry>> Entries per day (Y-m-d); multi-day events on every day */
    private function entriesByDay(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $days = [];
        $entries = CalendarSources::between($this->user(), $start, $end, $this->sources === [] ? null : $this->sources);
        foreach ($entries as $entry) {
            $first = max($entry->date, $start->toDateString());
            $last = min($entry->lastDate(), $end->toDateString());
            for ($day = CarbonImmutable::parse($first); $day->toDateString() <= $last; $day = $day->addDay()) {
                $days[$day->toDateString()][] = $entry;
            }
        }

        ksort($days);

        return $days;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        ['start' => $start, 'end' => $end] = $this->range();
        $anchor = $this->anchor();
        $byDay = $this->entriesByDay($start, $end);
        $available = CalendarSources::available($this->user());

        return [
            'mode' => $this->view_mode,
            'label' => $this->view_mode === 'month' ? Locales::month($anchor)
                : Locales::date($start).' – '.Locales::date($end),
            'today' => LocalDate::today()->toDateString(),
            'month' => $anchor->month,
            'weeks' => $this->view_mode === 'month' ? array_chunk(iterator_to_array($this->days($start, $end)), 7) : [],
            'byDay' => $byDay,
            'sourceOptions' => array_intersect_key(CalendarSources::SOURCES, array_flip($available)),
            'canCreate' => Gate::allows('create', CalendarEvent::class),
            'canEditEvents' => Gate::allows('update', new CalendarEvent),
            'limit' => self::DAY_LIMIT,
            'count' => count(array_unique(array_map(fn (CalendarEntry $entry): string => $entry->key, array_merge(...array_values($byDay))))),
        ];
    }

    /** @return iterable<int, CarbonImmutable> */
    private function days(CarbonImmutable $start, CarbonImmutable $end): iterable
    {
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            yield $day;
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('manageEvents')->label(__('Manage events'))->icon(Heroicon::OutlinedListBullet)->color('gray')
                ->url(fn (): string => CalendarEventResource::getUrl())->visible(fn (): bool => CalendarEventResource::canViewAny()),
            ActionGroup::make([
                Action::make('subscribe')->label(fn (): string => $this->user()->calendar_feed_token === null ? __('Create subscription link') : __('Create new subscription link'))
                    ->icon(Heroicon::OutlinedLink)->requiresConfirmation()->modalIcon(Heroicon::OutlinedCalendarDays)
                    ->modalHeading(__('Subscribe to the calendar in Outlook'))
                    ->modalDescription(fn (): string => __('The personal link shows the events and deadlines you may see in Outlook or another calendar app (:past days back, :future days ahead). Anyone who knows the link sees these entries without signing in.', ['past' => CalendarFeed::PAST_DAYS, 'future' => CalendarFeed::FUTURE_DAYS])
                        .($this->user()->calendar_feed_token === null ? '' : ' '.__('Your previous link becomes invalid.')))
                    ->modalSubmitActionLabel(__('Create link'))
                    ->action(function (): void {
                        abort_unless(CalendarFeed::enabled(), 403);
                        $this->feedUrl = CalendarFeed::issue($this->user());
                    }),
                Action::make('revokeFeed')->label(__('Revoke subscription link'))->icon(Heroicon::OutlinedNoSymbol)->color('danger')->requiresConfirmation()
                    ->modalHeading(__('Revoke subscription link?'))->modalDescription(__('Calendar apps using the link will no longer receive entries.'))
                    ->visible(fn (): bool => $this->user()->calendar_feed_token !== null)
                    ->action(function (): void {
                        CalendarFeed::revoke($this->user());
                        $this->feedUrl = null;
                        Notification::make()->title(__('Revoke subscription link'))->success()->send();
                    }),
            ])->label(__('Subscribe'))->icon(Heroicon::OutlinedRss)->button()->color('gray')->visible(fn (): bool => CalendarFeed::enabled()),
            $this->createEventAction(),
        ];
    }

    public function dismissFeedUrl(): void
    {
        $this->feedUrl = null;
    }

    public function createEventAction(): CreateAction
    {
        return CreateAction::make('createEvent')->label(__('Create event'))->model(CalendarEvent::class)->modalHeading(__('Create event'))
            ->schema(CalendarEventForm::sections())
            ->fillForm(fn (array $arguments): array => ['category' => 'appointment', 'starts_on' => $this->validDate($arguments['date'] ?? null)])
            ->authorize(fn (): bool => Gate::allows('create', CalendarEvent::class))->visible(fn (): bool => Gate::allows('create', CalendarEvent::class))
            ->successNotificationTitle(__('Event created'));
    }

    public function editEventAction(): EditAction
    {
        return EditAction::make('editEvent')->modalHeading(__('Edit event'))
            ->record(fn (array $arguments): ?CalendarEvent => CalendarEvent::find($arguments['event'] ?? null))
            ->schema(CalendarEventForm::sections())
            ->authorize(fn (?CalendarEvent $record): bool => $record !== null && Gate::allows('update', $record))
            ->extraModalFooterActions(fn (EditAction $action): array => [
                Action::make('openEvent')->label(__('Details'))->color('gray')->url(fn (): ?string => $action->getRecord() !== null ? CalendarEventResource::getUrl('view', ['record' => $action->getRecord()]) : null),
            ])
            ->successNotificationTitle(__('Event saved'));
    }

    private function validDate(mixed $date): string
    {
        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            ? $date : LocalDate::today()->toDateString();
    }
}
