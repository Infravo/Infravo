<x-filament-widgets::widget>
    <section class="fi-fdw-card ops-card ops-spending" aria-labelledby="spending-heading-{{ $this->getId() }}">
        <header class="ops-card-head">
            <div><h2 id="spending-heading-{{ $this->getId() }}">{{ __('Expenses over the year') }}</h2><p>{{ __('Recorded actual expenses · :year', ['year' => \App\LocalDate::year()]) }}</p></div>
            <a class="ops-text-link" href="{{ $url }}" aria-label="{{ __('Open annual budget') }}"><x-filament::icon icon="heroicon-m-arrow-up-right" /></a>
        </header>
        @if ($budget && $budget['recordCount'] > 0)
            <div class="ops-chart-block">
                {{ $this->chartTabs }}
                <details class="ops-chart-data"><summary>{{ __('Show monthly values') }}</summary>
                    <table><caption class="sr-only">{{ __('Actual expenses to date, future months without a value') }}</caption><thead><tr><th>{{ __('Month') }}</th><th>{{ __('Monthly') }}</th><th>{{ __('Cumulative') }}</th></tr></thead><tbody>
                    @foreach ($budget['months'] as $index => $month)
                        <tr><th>{{ $month }}</th><td>{{ $budget['monthly'][$index] === null ? '—' : \App\Eur::format($budget['monthly'][$index]) }}</td><td>{{ $budget['cumulative'][$index] === null ? '—' : \App\Eur::format($budget['cumulative'][$index]) }}</td></tr>
                    @endforeach
                    </tbody></table>
                </details>
            </div>
            <footer class="ops-card-foot"><span class="ops-dot" data-tone="blue"></span>{{ __('Booked budget expenses only') }}
                @if ($budget['futureAmount'] > 0)<span class="ops-future-note">{{ __('Plus :amount with a future booking date', ['amount' => \App\Eur::format($budget['futureAmount'])]) }}</span>@endif
            </footer>
        @else
            <div class="ops-empty"><x-filament::icon icon="heroicon-o-chart-bar" /><h3>{{ $budget ? __('No actual expenses yet') : __('No annual budget yet') }}</h3><p>{{ $budget ? __('Recorded expenses show the actual progression here.') : __('Create an annual budget to see expenses over time.') }}</p></div>
        @endif
    </section>
</x-filament-widgets::widget>
