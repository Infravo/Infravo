@php
    $advisories = \App\Models\SecurityAdvisory::query();
    $latest = $advisories->clone()->max('published_at');
    $open = \App\Models\SoftwareAdvisoryMatch::where('status', 'open')->count();
@endphp
<div class="text-sm text-gray-600 dark:text-gray-400">
    @if ($latest)
        {{ __(':count advisories stored · latest from :date · :open open matches', ['count' => \App\Locales::number($advisories->count()), 'date' => \Illuminate\Support\Carbon::parse($latest)->timezone(config('infravo.timezone'))->format(\App\Locales::dateTimeFormat()), 'open' => $open]) }}
    @else
        {!! __('No advisories loaded yet. The first retrieval runs at the next scheduled run or with :command.', ['command' => '<code>php artisan advisories:sync</code>']) !!}
    @endif
</div>
