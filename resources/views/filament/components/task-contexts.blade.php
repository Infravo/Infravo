@php($entries = \App\TaskContexts::entries($getRecord()))
<div class="space-y-2 text-sm">
    @forelse ($entries as $entry)
        <div class="flex flex-wrap items-center gap-2">
            <x-filament::badge color="gray">{{ $entry['type'] }}</x-filament::badge>
            <a href="{{ $entry['url'] }}" class="text-primary-600 dark:text-primary-400 hover:underline">{{ $entry['label'] }}</a>
        </div>
    @empty
        <p class="text-gray-500">{{ __('No available references.') }}</p>
    @endforelse
</div>
