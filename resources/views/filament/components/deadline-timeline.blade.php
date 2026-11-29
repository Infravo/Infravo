<section class="infravo-deadline-timeline" aria-labelledby="{{ $timeline['id'] }}-timeline-heading" wire:key="deadline-timeline-{{ $timeline['id'] }}-{{ $timeline['zoom'] }}-{{ $timeline['anchor'] }}">
    <div class="infravo-deadline-timeline-header">
        <div class="infravo-deadline-timeline-heading">
            <h2 id="{{ $timeline['id'] }}-timeline-heading">{{ $timeline['title'] }} · {{ $timeline['label'] }}</h2>
            <span>{{ $timeline['count'] }} {{ $timeline['count'] === 1 ? $timeline['singular'] : $timeline['plural'] }}</span>
        </div>
        <div class="infravo-deadline-timeline-controls">
            <x-filament::icon-button icon="heroicon-m-chevron-left" :label="__('Previous period')" wire:click="moveTimeline(-1)" wire:loading.attr="disabled" wire:target="moveTimeline,changeTimelineZoom,resetTimelineToToday" />
            <div class="infravo-deadline-timeline-zoom">
                <label class="fi-sr-only" for="{{ $timeline['id'] }}-timeline-zoom">{{ __('Time scale') }}</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="{{ $timeline['id'] }}-timeline-zoom" wire:change="changeTimelineZoom($event.target.value)" wire:loading.attr="disabled" wire:target="moveTimeline,changeTimelineZoom,resetTimelineToToday">
                        @foreach (\App\TimelineWindow::ZOOMS as $value => $label)
                            <option value="{{ $value }}" @selected($timeline['zoom'] === $value)>{{ __($label) }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
            <x-filament::icon-button icon="heroicon-m-chevron-right" :label="__('Next period')" wire:click="moveTimeline(1)" wire:loading.attr="disabled" wire:target="moveTimeline,changeTimelineZoom,resetTimelineToToday" />
            <x-filament::button type="button" color="gray" size="sm" wire:click="resetTimelineToToday" wire:loading.attr="disabled" wire:target="moveTimeline,changeTimelineZoom,resetTimelineToToday">{{ __('Today') }}</x-filament::button>
        </div>
    </div>
    @error('timelineZoom')
        <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
    @enderror
    @if ($timeline['legend'])
        <div class="infravo-deadline-timeline-legend">
            @foreach ($timeline['legend'] as $kind => $label)
                <span><span class="infravo-deadline-timeline-key is-{{ $kind }}" aria-hidden="true"></span>{{ $label }}</span>
            @endforeach
        </div>
    @endif
    <div class="infravo-deadline-timeline-scroll" tabindex="0" role="region" aria-label="{{ __('Timeline :period', ['period' => $timeline['label']]) }}">
        <div class="infravo-deadline-timeline-axis">
            <div class="infravo-deadline-timeline-track">
                @foreach ($timeline['markers'] as $month)
                    <span class="infravo-deadline-timeline-month" style="--position: {{ $month['position'] }}%">{{ $month['label'] }}</span>
                @endforeach
                @if ($timeline['today'] !== null)
                    <span class="infravo-deadline-timeline-today" aria-label="{{ __('Today, :date', ['date' => $timeline['todayDate']]) }}" style="--position: {{ $timeline['today'] }}%"><span>{{ __('Today') }}</span></span>
                @endif
                @foreach ($timeline['groups'] as $group)
                    <div class="infravo-deadline-timeline-point" style="--position: {{ $group['position'] }}%" wire:key="timeline-group-{{ $group['date'] }}-{{ $group['items'][0]['key'] }}">
                        @if (count($group['items']) === 1)
                            <button type="button" class="infravo-deadline-timeline-dot is-{{ $group['items'][0]['color'] }}"
                                aria-label="{{ $group['label'] }}" x-tooltip="{ content: @js($group['label']), theme: $store.theme }"
                                wire:click="openTimelineRecord({{ $group['items'][0]['id'] }})">
                                <span aria-hidden="true"></span>
                            </button>
                        @else
                            <x-filament::dropdown placement="top-start" :teleport="true" :shift="true" width="sm" max-height="16rem">
                                <x-slot name="trigger">
                                    <button type="button" class="infravo-deadline-timeline-dot is-group" aria-label="{{ $group['label'] }}"
                                        x-tooltip="{ content: @js($group['label']), theme: $store.theme }">
                                        <span aria-hidden="true">{{ count($group['items']) }}</span>
                                    </button>
                                </x-slot>
                                <x-filament::dropdown.list>
                                    @foreach ($group['items'] as $task)
                                        <x-filament::dropdown.list.item wire:click="openTimelineRecord({{ $task['id'] }})">
                                            <span class="infravo-deadline-timeline-menu-item"><span>{{ $task['title'] }}</span><small>{{ $task['date'] }} · {{ $task['detail'] }}</small></span>
                                        </x-filament::dropdown.list.item>
                                    @endforeach
                                </x-filament::dropdown.list>
                            </x-filament::dropdown>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>
    @if ($timeline['count'] === 0)
        <p class="infravo-deadline-timeline-empty">{{ __('No matching :items in the period :period.', ['items' => $timeline['plural'], 'period' => $timeline['label']]) }}</p>
    @endif
</section>
