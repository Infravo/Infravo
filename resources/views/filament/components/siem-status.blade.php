@php
    $state = \App\Models\AuditForwarding::state();
    $latest = (int) \Illuminate\Support\Facades\DB::connection(config('audit.connection'))->table(config('audit.table'))->max('seq');
    $pending = max(0, $latest - $state->last_seq);
@endphp
<div wire:poll.15s class="text-sm text-gray-600 dark:text-gray-400">
    @if ($state->last_error)
        <p role="status" class="mb-2 text-danger-600 dark:text-danger-400">{{ __('Last attempt failed (:count×): :error', ['count' => $state->consecutive_failures, 'error' => $state->last_error]) }}</p>
    @endif
    {{ __('Transferred up to entry :sent of :latest · :pending pending', ['sent' => \App\Locales::number($state->last_seq), 'latest' => \App\Locales::number($latest), 'pending' => \App\Locales::number($pending)]) }}
    @if ($state->last_success_at)
        · {{ __('last successful on :date', ['date' => $state->last_success_at->timezone('Europe/Berlin')->format(\App\Locales::dateTimeFormat())]) }}
    @endif
</div>
