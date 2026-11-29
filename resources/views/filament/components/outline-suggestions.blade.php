@if (! empty($articles))
    <div class="infravo-outline-suggestions rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10" role="region" aria-label="{{ $heading ?? __('Matching articles') }}">
        <p class="mb-2 flex items-center gap-2 font-semibold text-gray-950 dark:text-white">
            <x-filament::icon icon="heroicon-o-book-open" class="h-4 w-4" aria-hidden="true" />
            {{ $heading ?? __('Matching articles') }}
        </p>
        <ul class="space-y-2" role="list">
            @foreach ($articles as $article)
                <li>
                    <a href="{{ $article['url'] }}" target="_blank" rel="noopener noreferrer" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $article['title'] }}</a>
                    @if ($article['context'] !== '')
                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $article['context'] }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif
