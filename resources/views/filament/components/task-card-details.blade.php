@php
    /** @var \App\Models\Task $record */
    $priorityLabel = __(\App\Models\Task::PRIORITIES[$record->priority] ?? $record->priority);
    $assigneeName = $record->assignee?->name;
    $assigneeLabel = filled($assigneeName) ? __('Responsible: :name', ['name' => $assigneeName]) : __('Unassigned');
    $assigneeInitials = filled($assigneeName)
        ? implode('', array_map(
            static fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)),
            array_slice(preg_split('/\s+/u', trim($assigneeName)) ?: [], 0, 2),
        ))
        : null;
    $dueLabel = $record->due_on ? __('Due on: :date', ['date' => \App\Locales::date($record->due_on)]) : __('No due date');
@endphp

<div class="infravo-task-card-details">
    @if ($record->subtasks_count > 0)
        <div class="infravo-task-card-progress">
            <span>{{ __(':done / :total done', ['done' => $record->completed_subtasks_count, 'total' => $record->subtasks_count]) }}</span>
            <progress
                value="{{ $record->completed_subtasks_count }}"
                max="{{ $record->subtasks_count }}"
                aria-label="{{ __('Checklist') }}"
                aria-valuetext="{{ __(':done of :total checklist items done', ['done' => $record->completed_subtasks_count, 'total' => $record->subtasks_count]) }}"
            ></progress>
        </div>
    @endif

    <div class="infravo-task-card-meta">
        <x-filament::badge
            :color="\App\Models\Task::PRIORITY_COLORS[$record->priority]"
            icon="heroicon-o-flag"
            size="sm"
            :tooltip="__('Priority: :priority', ['priority' => $priorityLabel])"
            :aria-label="__('Priority: :priority', ['priority' => $priorityLabel])"
        >
            {{ $priorityLabel }}
        </x-filament::badge>

        <span
            class="infravo-task-card-due"
            aria-label="{{ $dueLabel }}"
            title="{{ $dueLabel }}"
            x-tooltip="{ content: @js($dueLabel), theme: $store.theme }"
        >
            <x-filament::icon icon="heroicon-o-calendar-days" aria-hidden="true" />
            @if ($record->due_on)
                <time datetime="{{ $record->due_on->format('Y-m-d') }}">{{ \App\Locales::date($record->due_on) }}</time>
            @else
                <span aria-hidden="true">—</span>
            @endif
        </span>

        <span
            class="infravo-task-card-assignee"
            role="img"
            aria-label="{{ $assigneeLabel }}"
            title="{{ $assigneeLabel }}"
            x-tooltip="{ content: @js($assigneeLabel), theme: $store.theme }"
        >
            @if ($assigneeInitials)
                <span aria-hidden="true">{{ $assigneeInitials }}</span>
            @else
                <x-filament::icon icon="heroicon-o-user-circle" aria-hidden="true" />
            @endif
        </span>
    </div>
</div>
