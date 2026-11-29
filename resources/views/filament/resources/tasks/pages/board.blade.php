<x-filament-panels::page>
    <div class="infravo-task-board-content">
        @include('filament.components.deadline-timeline', ['timeline' => $this->getDeadlineTimeline()])
        <div class="infravo-task-board-columns">{{ $this->board }}</div>
    </div>
</x-filament-panels::page>
