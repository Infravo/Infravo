@php
    $status = \Illuminate\Support\Facades\Cache::get('directory:sync');
    $job = \Illuminate\Support\Facades\Cache::get('directory:sync-job');
@endphp
<div wire:poll.15s class="text-sm text-gray-600 dark:text-gray-400">
    @if (($job['status'] ?? null) === 'running' && \Illuminate\Support\Carbon::parse($job['at'])->isAfter(now()->subMinutes(10)))
        <p role="status" class="mb-2">{{ __('User accounts are being synced …') }}</p>
    @elseif (($job['status'] ?? null) === 'failed')
        <p role="status" class="mb-2 text-danger-600 dark:text-danger-400">{{ __('The last sync failed: :error', ['error' => $job['message'] ?? __('Check the connection and settings.')]) }}</p>
    @endif
    @if ($status)
        {{ __('Last sync: :date · :users accounts · :created new · :disabled disabled · :removed removed · :tasks tasks', ['date' => \Illuminate\Support\Carbon::parse($status['at'])->timezone(config('infravo.timezone'))->format(\App\Locales::dateTimeFormat()), 'users' => $status['users'], 'created' => $status['created'], 'disabled' => $status['disabled'], 'removed' => $status['removed'], 'tasks' => $status['tasks']]) }}{{ $status['baseline'] ? ' '.__('(baseline recorded)') : '' }}
    @else
        {{ __('No sync has run yet.') }}
    @endif
</div>
