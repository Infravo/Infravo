@php
    /** @var \App\Services\Calendar\CalendarEntry $entry */
    $compact ??= false;
    $editable = $entry->eventId !== null && ($canEditEvents ?? false);
    $time = $entry->startTime !== null ? $entry->startTime.($entry->endTime !== null && ! $compact ? '–'.$entry->endTime : '') : null;
    $label = $entry->kind.': '.$entry->title.($entry->subtitle ? ' · '.$entry->subtitle : '').($time ? ' · '.$time : '').($entry->overdue ? ' · '.__('overdue') : '');
    $classes = 'infravo-calendar-entry'.($entry->overdue ? ' is-overdue' : '');
@endphp
@if ($editable)
    <button type="button" class="{{ $classes }}" data-tone="{{ $entry->tone() }}" title="{{ $label }}" wire:click="mountAction('editEvent', { event: {{ $entry->eventId }} })">
@else
    <a href="{{ $entry->url }}" class="{{ $classes }}" data-tone="{{ $entry->tone() }}" title="{{ $label }}">
@endif
        <span class="infravo-calendar-entry-marker" aria-hidden="true"></span>
        @if ($compact)
            <span class="infravo-calendar-entry-text">@if ($time)<span class="infravo-calendar-entry-time">{{ $time }}</span> @endif{{ $entry->title }}</span>
        @else
            <span class="infravo-calendar-entry-time">{{ $time ?? __('all day') }}</span>
            <span class="infravo-calendar-entry-body">
                <strong>{{ $entry->title }}</strong>
                <small>{{ $entry->kind }}@if ($entry->subtitle) · {{ $entry->subtitle }}@endif</small>
            </span>
            @if ($entry->overdue)
                <x-filament::badge color="danger" size="sm">{{ __('Overdue') }}</x-filament::badge>
            @endif
        @endif
@if ($editable)
    </button>
@else
    </a>
@endif
