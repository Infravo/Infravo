@php
    $tone = match ($metric->getColor()) { 'danger' => 'rose', 'warning' => 'amber', 'gray' => 'slate', default => 'blue' };
@endphp
<x-filament-widgets::widget>
    <a href="{{ $metric->getUrl() }}" class="fi-fdw-card ops-card ops-metric" data-tone="{{ $tone }}">
        <div class="ops-metric-head">
            <span class="ops-eyebrow">{{ $metric->getLabel() }}</span>
            <span class="ops-metric-icon" aria-hidden="true"><x-filament::icon :icon="$metric->getIcon()" /></span>
        </div>
        <strong class="ops-metric-value">{{ str_replace(' €', "\u{00A0}€", $metric->getFormattedValue()) }}</strong>
        <div class="ops-metric-foot"><p>{{ str_replace(' €', "\u{00A0}€", $metric->getDescription() ?? '') }}</p><x-filament::icon icon="heroicon-m-arrow-up-right" class="ops-arrow" /></div>
    </a>
</x-filament-widgets::widget>
