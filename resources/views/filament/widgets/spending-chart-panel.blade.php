<div data-ops-chart data-chart-mode="{{ $chartMode }}" data-chart-series="{{ $chartMode === 'monthly' ? __('Monthly') : __('Cumulative') }}" class="ops-chart-block">
    <div class="ops-chart-summary">
        <div><strong class="ops-money">{{ \App\Eur::format($budget['bookedToDate']) }}</strong><span>{{ __('recorded up to :date', ['date' => \App\Locales::date(\App\LocalDate::today())]) }}</span></div>
    </div>
    <script type="application/json" data-chart-payload>{!! \Illuminate\Support\Js::encode($chart) !!}</script>
    <div data-chart-canvas class="ops-chart ops-chart-spending" wire:ignore role="img" aria-label="{{ $chartMode === 'monthly' ? __('Monthly actual expenses in euros. The values are in the expandable data table.') : __('Cumulative actual expenses in euros. The values are in the expandable data table.') }}"></div>
    <p data-chart-error class="ops-chart-error" hidden>{{ __('The chart could not be loaded. The values are in the data table.') }}</p>
</div>
