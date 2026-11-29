<div class="space-y-3 text-sm" wire:poll.15s>
    @foreach ($getRecord()->intuneScriptExecutions()->get() as $execution)
        <div class="flex items-start justify-between gap-4">
            <div class="min-w-0">
                <div class="font-medium">{{ $execution->script_name }}</div>
                <p class="mt-1 text-gray-500 dark:text-gray-400">{{ $execution->message ?: __('Job is being prepared.') }}</p>
                <time class="text-xs text-gray-500">{{ $execution->created_at->timezone(config('infravo.timezone'))->format(\App\Locales::dateTimeFormat()) }}</time>
            </div>
            <x-filament::badge :color="match ($execution->status) { 'accepted' => 'info', 'failed' => 'danger', 'unknown' => 'warning', default => 'gray' }">
                {{ match ($execution->status) { 'accepted' => __('Accepted'), 'failed' => __('Rejected'), 'unknown' => __('Unclear'), 'dispatching' => __('Sending'), default => __('Scheduled') } }}
            </x-filament::badge>
        </div>
    @endforeach
</div>
