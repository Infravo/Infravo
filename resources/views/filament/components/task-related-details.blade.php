@php
    /** @var \App\Models\Task $record */
    $details = \App\TaskEditor::details($record);
    $links = \App\TaskEditor::visibleLinks($record);
@endphp

<div class="grid gap-6 sm:grid-cols-2">
    <section class="space-y-3" aria-label="{{ __('Checklist') }}">
        <h3 class="font-semibold">{{ __('Checklist') }}</h3>
        <ul class="space-y-2">
            @forelse ($details['subtasks'] as $subtask)
                <li class="flex items-start gap-2">
                    <x-filament::icon :icon="$subtask['is_completed'] ? 'heroicon-o-check-circle' : 'heroicon-o-minus-circle'" class="h-5 w-5 shrink-0" aria-hidden="true" />
                    <span><span class="sr-only">{{ $subtask['is_completed'] ? __('Done:') : __('Open:') }}</span> {{ $subtask['title'] }}</span>
                </li>
            @empty
                <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No checklist items') }}</li>
            @endforelse
        </ul>
    </section>
    <section class="space-y-3" aria-label="{{ __('Linked tasks') }}">
        <h3 class="font-semibold">{{ __('Linked tasks') }}</h3>
        <ul class="space-y-2">
            @forelse ($links as $link)
                @php($other = $link->otherTask($record))
                <li class="text-sm">
                    {{ __(\App\Models\TaskLink::TYPES[$link->typeFor($record)] ?? $link->typeFor($record)) }}
                    <a class="font-medium text-primary-600 dark:text-primary-400 hover:underline" href="{{ \App\Filament\Resources\Tasks\TaskResource::getUrl('view', ['record' => $other]) }}">{{ $other->title }}</a>
                </li>
            @empty
                <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No linked tasks') }}</li>
            @endforelse
        </ul>
    </section>
</div>
