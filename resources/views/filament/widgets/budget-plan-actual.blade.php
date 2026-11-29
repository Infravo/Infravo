<x-filament-widgets::widget>
    <section class="fi-fdw-card ops-card ops-budget" aria-labelledby="budget-heading-{{ $this->getId() }}">
        <header class="ops-card-head"><div><h2 id="budget-heading-{{ $this->getId() }}">{{ __('Plan / Actual :year', ['year' => \App\LocalDate::year()]) }}</h2><p>{{ __('Expenses by budget category') }}</p></div><a href="{{ $url }}" class="ops-text-link" aria-label="{{ __('Open budget details') }}"><x-filament::icon icon="heroicon-m-arrow-up-right" /></a></header>
        @if ($budget)
            @php
                $status = match (true) { $budget['remaining'] < 0 => __('Exceeded'), $budget['plan'] === 0 => __('Unplanned'), $budget['remaining'] === 0 => __('Used up'), default => __('Available') };
                $percentage = $budget['utilization'];
            @endphp
            <div class="ops-budget-summary">
                <span class="ops-badge" data-tone="{{ $budget['remaining'] < 0 ? 'rose' : 'green' }}">{{ $status }}</span>
                <span class="ops-muted">{{ $percentage === null ? __('No planned amount') : __(':percentage used', ['percentage' => \Illuminate\Support\Number::percentage($percentage, maxPrecision: 1, locale: \App\Locales::current())]) }}</span>
                <strong class="ops-money">{{ \App\Eur::format($budget['remaining']) }}</strong><span class="ops-muted">{{ __('Remaining · :name', ['name' => $budget['name']]) }}</span>
            </div>
            <dl class="ops-budget-totals">
                <div><dt>{{ __('Plan') }}</dt><dd class="ops-money">{{ \App\Eur::format($budget['plan']) }}</dd></div>
                <div><dt>{{ __('Actual') }}</dt><dd class="ops-money">{{ \App\Eur::format($budget['actual']) }}</dd></div>
                <div><dt>{{ __('Still expected') }}</dt><dd class="ops-money">{{ \App\Eur::format($budget['expected']) }}</dd></div>
                <div><dt>{{ __('Forecast') }}</dt><dd class="ops-money">{{ \App\Eur::format($budget['forecast']) }}</dd></div>
            </dl>
            <div class="ops-progress-list">
                @forelse ($budget['categories'] as $category)
                    <div class="ops-progress-item">
                        <div class="ops-progress-label"><span>{{ $category['label'] }}</span><b>{{ $category['percentage'] === null ? __('No plan') : \Illuminate\Support\Number::percentage($category['percentage'], maxPrecision: 1, locale: \App\Locales::current()) }}</b></div>
                        @if ($category['percentage'] !== null)
                            <div class="ops-progress-track" role="progressbar" aria-label="{{ __(':category: budget utilization', ['category' => $category['label']]) }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ min(100, $category['percentage']) }}" aria-valuetext="{{ __(':percentage of plan', ['percentage' => \Illuminate\Support\Number::percentage($category['percentage'], maxPrecision: 1, locale: \App\Locales::current())]) }}">
                                <span data-tone="{{ $category['percentage'] > 100 ? 'rose' : $category['color'] }}" style="width: {{ min(100, max(0, $category['percentage'])) }}%"></span>
                            </div>
                        @else
                            <div class="ops-progress-track ops-progress-unplanned" aria-hidden="true"></div>
                        @endif
                        <p class="ops-progress-amount"><span class="ops-money">{{ \App\Eur::format($category['actual']) }}</span> <span>{{ __('of') }} <span class="ops-money">{{ \App\Eur::format($category['plan']) }}</span></span></p>
                    </div>
                @empty
                    <p class="ops-muted">{{ __('No plan items or expenses recorded yet.') }}</p>
                @endforelse
            </div>
        @else
            <div class="ops-empty"><x-filament::icon icon="heroicon-o-banknotes" /><h3>{{ __('No annual budget yet') }}</h3><p>{{ __('Create an annual budget to compare plan and actual.') }}</p></div>
        @endif
    </section>
</x-filament-widgets::widget>
