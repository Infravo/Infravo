@php
    /** @var list<array{version:string, date:?string, html:\Illuminate\Support\HtmlString}> $changes */
@endphp
<div class="ifv-release-changes">
    @foreach ($changes as $change)
        <section class="ifv-release-changes-version" aria-labelledby="release-{{ Str::slug($change['version']) }}">
            <h3 id="release-{{ Str::slug($change['version']) }}" class="text-base font-semibold text-gray-950 dark:text-white">
                {{ $change['version'] }}
                @if ($change['date'])
                    <span class="ms-1 text-sm font-normal text-gray-500 dark:text-gray-400">{{ \App\Locales::date(\Carbon\CarbonImmutable::parse($change['date'])) }}</span>
                @endif
            </h3>
            <div class="fi-prose mt-2 text-sm">{{ $change['html'] }}</div>
        </section>
    @endforeach
</div>
