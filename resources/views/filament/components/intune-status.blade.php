@php
    $tenant = app(\App\ApplicationSettings::class)->values()['intune_tenant_id'];
    $status = $tenant ? \Illuminate\Support\Facades\Cache::get('intune:sync:'.strtolower($tenant)) : null;
    $job = $tenant ? \Illuminate\Support\Facades\Cache::get('intune:sync-job:'.strtolower($tenant)) : null;
@endphp
<div wire:poll.15s class="text-sm text-gray-600 dark:text-gray-400">
    @if (($job['status'] ?? null) === 'running' && \Illuminate\Support\Carbon::parse($job['at'])->isAfter(now()->subMinutes(3)))
        <p role="status" class="mb-2">{{ __('Importing and syncing Intune devices …') }}</p>
    @elseif (($job['status'] ?? null) === 'failed')
        <p role="status" class="mb-2 text-danger-600 dark:text-danger-400">{{ __('The last sync failed. Check the connection and permissions.') }}</p>
    @endif
    @if ($status)
        {{ __('Last sync: :date · :devices devices · :created newly imported · :updated updated · :linked assigned · :unmatched unassigned', ['date' => \Illuminate\Support\Carbon::parse($status['at'])->timezone(config('infravo.timezone'))->format(\App\Locales::dateTimeFormat()), 'devices' => $status['devices'], 'created' => $status['created'] ?? 0, 'updated' => $status['updated'] ?? 0, 'linked' => $status['linked'], 'unmatched' => $status['unmatched']]) }}
    @else
        {{ __('No successful device sync yet. Save the credentials and test the connection.') }}
    @endif
</div>
