<x-filament-panels::page>
    @if ($feedUrl)
        <x-filament::section icon="heroicon-o-link" icon-color="success" :heading="__('Your calendar subscription link')">
            <p class="text-sm">{{ __('Copy the link now and add it in Outlook under "Add calendar → Subscribe from web". For security reasons it will not be shown again.') }}</p>
            <div x-data="{ copied: false }" class="mt-3 flex flex-wrap items-center gap-3">
                <code class="break-all rounded-lg bg-gray-100 px-3 py-2 font-mono text-sm dark:bg-white/10" data-calendar-feed>{{ $feedUrl }}</code>
                <x-filament::button size="sm" color="gray" x-on:click="navigator.clipboard.writeText(@js($feedUrl)).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                    <span x-show="!copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span>
                </x-filament::button>
                <x-filament::button size="sm" color="gray" tag="a" :href="preg_replace('/^https?:/', 'webcal:', $feedUrl)">{{ __('Open in calendar app') }}</x-filament::button>
                <x-filament::button size="sm" color="gray" wire:click="dismissFeedUrl">{{ __('Close') }}</x-filament::button>
            </div>
        </x-filament::section>
    @endif

    <section class="infravo-calendar" aria-labelledby="calendar-heading">
        <div class="infravo-calendar-toolbar">
            <div class="infravo-calendar-nav">
                <x-filament::icon-button icon="heroicon-m-chevron-left" :label="$mode === 'month' ? __('Previous month') : __('Previous weeks')" color="gray" wire:click="move(-1)" />
                <x-filament::icon-button icon="heroicon-m-chevron-right" :label="$mode === 'month' ? __('Next month') : __('Next weeks')" color="gray" wire:click="move(1)" />
                <x-filament::button color="gray" size="sm" wire:click="goToToday">{{ __('Today') }}</x-filament::button>
                <h2 id="calendar-heading">{{ $label }}</h2>
                <span class="infravo-calendar-count">{{ trans_choice(':count entry|:count entries', $count, ['count' => $count]) }}</span>
            </div>
            <div class="infravo-calendar-options">
                <x-filament::dropdown placement="bottom-end" width="xs">
                    <x-slot name="trigger">
                        <x-filament::button color="gray" size="sm" icon="heroicon-m-funnel" :badge="$sources === [] ? null : count($sources)">{{ __('Show') }}</x-filament::button>
                    </x-slot>
                    <div class="infravo-calendar-filter">
                        <p>{{ $sources === [] ? __('Areas · all') : __('Areas') }}</p>
                        @foreach ($sourceOptions as $key => $source)
                            <label wire:key="source-{{ $key }}">
                                <x-filament::input.checkbox wire:model.live="sources" value="{{ $key }}" />
                                <span class="infravo-calendar-key" data-tone="{{ $source['tone'] }}" aria-hidden="true"></span>
                                <span>{{ __($source['label']) }}</span>
                            </label>
                        @endforeach
                        @if ($sources !== [])
                            <x-filament::link tag="button" size="sm" wire:click="$set('sources', [])">{{ __('Show all') }}</x-filament::link>
                        @endif
                    </div>
                </x-filament::dropdown>
                <div class="infravo-calendar-switch" role="group" aria-label="{{ __('View') }}">
                    @foreach (\App\Filament\Pages\Calendar::VIEWS as $value => $viewLabel)
                        <button type="button" wire:click="switchView('{{ $value }}')" aria-pressed="{{ $mode === $value ? 'true' : 'false' }}" @class(['is-active' => $mode === $value])>{{ __($viewLabel) }}</button>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="infravo-calendar-legend">
            @foreach ($sourceOptions as $key => $source)
                @if ($sources === [] || in_array($key, $sources, true))
                    <span><span class="infravo-calendar-key" data-tone="{{ $source['tone'] }}" aria-hidden="true"></span>{{ __($source['label']) }}</span>
                @endif
            @endforeach
        </div>

        @if ($mode === 'month')
            <div class="infravo-calendar-month" role="grid" aria-labelledby="calendar-heading">
                <div class="infravo-calendar-weekdays" role="row">
                    @foreach ([__('Mon'), __('Tue'), __('Wed'), __('Thu'), __('Fri'), __('Sat'), __('Sun')] as $weekday)
                        <span role="columnheader">{{ $weekday }}</span>
                    @endforeach
                </div>
                @foreach ($weeks as $week)
                    <div class="infravo-calendar-week" role="row">
                        @foreach ($week as $day)
                            @php($key = $day->toDateString())
                            @php($entries = $byDay[$key] ?? [])
                            <div role="gridcell" wire:key="day-{{ $key }}" @class(['infravo-calendar-day', 'is-outside' => $day->month !== $month, 'is-today' => $key === $today, 'is-weekend' => $day->isWeekend()])>
                                <div class="infravo-calendar-day-head">
                                    <button type="button" class="infravo-calendar-day-number" wire:click="showDay('{{ $key }}')" aria-label="{{ __('Show :date as a list', ['date' => $day->locale(\App\Locales::current())->isoFormat('dddd, LL')]) }}">{{ $day->day }}</button>
                                    @if ($canCreate)
                                        <button type="button" class="infravo-calendar-day-add" wire:click="mountAction('createEvent', { date: '{{ $key }}' })" aria-label="{{ __('Create event on :date', ['date' => \App\Locales::date($day)]) }}">
                                            <x-filament::icon icon="heroicon-m-plus" />
                                        </button>
                                    @endif
                                </div>
                                <div class="infravo-calendar-day-entries">
                                    @foreach (array_slice($entries, 0, $limit) as $entry)
                                        @include('filament.components.calendar-entry', ['entry' => $entry, 'canEditEvents' => $canEditEvents, 'compact' => true])
                                    @endforeach
                                    @if (count($entries) > $limit)
                                        <button type="button" class="infravo-calendar-more" wire:click="showDay('{{ $key }}')">{{ __('+:count more', ['count' => count($entries) - $limit]) }}</button>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        @else
            <div class="infravo-calendar-list">
                @forelse ($byDay as $key => $entries)
                    @php($day = \Carbon\CarbonImmutable::parse($key))
                    <section class="infravo-calendar-list-day" wire:key="list-{{ $key }}" aria-labelledby="list-{{ $key }}">
                        <h3 id="list-{{ $key }}" @class(['is-today' => $key === $today])>
                            <span>{{ $day->locale(\App\Locales::current())->translatedFormat('l') }}</span> {{ \App\Locales::date($day) }}
                            @if ($key === $today)<x-filament::badge size="sm">{{ __('Today') }}</x-filament::badge>@endif
                        </h3>
                        <div class="infravo-calendar-list-entries">
                            @foreach ($entries as $entry)
                                @include('filament.components.calendar-entry', ['entry' => $entry, 'canEditEvents' => $canEditEvents, 'compact' => false])
                            @endforeach
                        </div>
                    </section>
                @empty
                    <div class="infravo-calendar-empty">
                        <x-filament::icon icon="heroicon-o-calendar-days" />
                        <h3>{{ __('No entries') }}</h3>
                        <p>{{ $sources === [] ? __('There are no events or deadlines in :period.', ['period' => $label]) : __('There are no events or deadlines in the selected areas in :period.', ['period' => $label]) }}</p>
                    </div>
                @endforelse
            </div>
        @endif
    </section>
</x-filament-panels::page>
