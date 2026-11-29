<x-filament-widgets::widget>
    <section class="fi-fdw-card ops-card ops-workload" aria-labelledby="workload-heading-{{ $this->getId() }}">
        <header class="ops-card-head"><div><h2 id="workload-heading-{{ $this->getId() }}">{{ __('Open items') }}</h2><p>{{ __('Current status of the enabled areas') }}</p></div><span class="ops-header-icon"><x-filament::icon icon="heroicon-o-rectangle-stack" /></span></header>
        <div class="ops-workload-list">
            @foreach ($sections as $section)
                <div class="ops-workload-item">
                    <a href="{{ $section['url'] }}" class="ops-workload-heading"><span>{{ $section['label'] }}</span><strong>{{ $section['headline'] }}</strong><x-filament::icon icon="heroicon-m-chevron-right" /></a>
                    <div class="ops-segments" aria-hidden="true">
                        @foreach ($section['segments'] as $segment)
                            @if ($segment['value'] > 0)<span data-tone="{{ $segment['color'] }}" style="width: {{ $section['total'] > 0 ? $segment['value'] / $section['total'] * 100 : 0 }}%"></span>@endif
                        @endforeach
                    </div>
                    <div class="ops-segment-legend">
                        @foreach ($section['segments'] as $segment)<span><i class="ops-dot" data-tone="{{ $segment['color'] }}"></i>{{ $segment['label'] }} <b>{{ $segment['value'] }}</b></span>@endforeach
                    </div>
                    <p class="ops-workload-detail">{{ $section['detail'] }}</p>
                </div>
            @endforeach
        </div>
    </section>
</x-filament-widgets::widget>
