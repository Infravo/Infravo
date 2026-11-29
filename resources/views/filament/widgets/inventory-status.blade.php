<x-filament-widgets::widget>
    <section class="fi-fdw-card ops-card ops-inventory" aria-labelledby="inventory-heading-{{ $this->getId() }}">
        <header class="ops-card-head"><div><h2 id="inventory-heading-{{ $this->getId() }}">{{ __('Devices by status') }}</h2><p>{{ __('Current inventory') }}</p></div><a href="{{ $url }}" class="ops-text-link" aria-label="{{ __('Open inventory') }}"><x-filament::icon icon="heroicon-m-arrow-up-right" /></a></header>
        @if ($inventory['total'] > 0)
            <div class="ops-inventory-body">
            <div data-ops-chart data-chart-count-label="{{ __(':count devices') }}" class="ops-chart-block ops-inventory-chart">
                <script type="application/json" data-chart-payload>{!! \Illuminate\Support\Js::encode([...$chart, 'slices' => array_map(fn (array $slice): array => [...$slice, 'name' => __($slice['name'])], $chart['slices'])]) !!}</script>
                <div data-chart-canvas class="ops-chart ops-chart-inventory" wire:ignore role="img" aria-label="{{ __('Devices by status. The exact values are in the list below.') }}"></div>
                <div class="ops-donut-center" aria-hidden="true"><strong>{{ $inventory['total'] }}</strong><span>{{ __('Devices in total') }}</span></div>
                <p data-chart-error class="ops-chart-error" hidden>{{ __('Chart not available. The status values are below.') }}</p>
            </div>
            <ul class="ops-inventory-legend" aria-label="{{ __('Total: :count devices', ['count' => $inventory['total']]) }}">
                @foreach ($inventory['slices'] as $slice)
                    <li aria-label="{{ __($slice['name']) }} · {{ $slice['value'] }}"><span class="ops-dot" data-tone="{{ $slice['color'] }}"></span><span>{{ __($slice['name']) }}<span class="sr-only"> · {{ $slice['value'] }}</span></span><b aria-hidden="true">{{ $slice['value'] }}</b></li>
                @endforeach
            </ul>
            </div>
        @else
            <div class="ops-empty"><x-filament::icon icon="heroicon-o-computer-desktop" /><h3>{{ __('No inventory devices yet') }}</h3><p>{{ __('Add devices to the inventory to see their status distribution.') }}</p></div>
        @endif
    </section>
</x-filament-widgets::widget>
