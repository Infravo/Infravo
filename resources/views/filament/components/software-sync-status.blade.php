@php
    $tenant = strtolower((string) (app(\App\ApplicationSettings::class)->values()['intune_tenant_id'] ?? ''));
    $status = $tenant !== '' ? \App\Services\Software\SoftwareInventory::status($tenant) : null;
    $progress = $tenant !== '' ? app(\App\Services\Software\SoftwareInventory::class)->progress($tenant) : ['total' => 0, 'waiting' => 0];
    $running = $tenant !== '' && \App\Jobs\SyncIntuneSoftware::isRunning($tenant);
    $format = fn (string $date): string => \Illuminate\Support\Carbon::parse($date)->timezone(config('infravo.timezone'))->format(\App\Locales::dateTimeFormat());
    $error = $status['error'] ?? null;
@endphp
<div wire:poll.15s class="space-y-1 text-sm text-gray-600 dark:text-gray-400">
    @if ($running)
        <p role="status">{{ __('Reading installed apps from Intune …') }}</p>
    @endif
    @if ($progress['total'] === 0)
        <p>{{ __('No Intune devices imported yet. Installed apps are read for the devices of the Intune device sync.') }}</p>
    @else
        <p>{{ __(':done of :total Intune devices up to date · :waiting waiting', ['done' => \App\Locales::number($progress['total'] - $progress['waiting']), 'total' => \App\Locales::number($progress['total']), 'waiting' => \App\Locales::number($progress['waiting'])]) }}</p>
    @endif
    @if ($status)
        <p>{{ __('Last run: :date · :devices devices read · :failed failed · :changed changes', ['date' => $format($status['at']), 'devices' => $status['devices'], 'failed' => $status['failed'], 'changed' => $status['changed']]) }}</p>
    @endif
    @if ($error)
        <p role="alert" class="text-danger-600 dark:text-danger-400">
            {{ __('Last error (:date):', ['date' => $format($error['at'])]) }}
            @switch($error['status'])
                @case(401)
                @case(403)
                    {{ __('Microsoft refused access (HTTP :status). The app registration needs the application permission DeviceManagementManagedDevices.Read.All (type "Application", not "Delegated") with admin consent.', ['status' => $error['status']]) }}
                    @break
                @case(429)
                    {{ __('Microsoft is throttling requests (HTTP 429). The next run continues automatically.') }}
                    @break
                @default
                    {{ $error['message'] }}
            @endswitch
        </p>
        @if (filled($error['detail'] ?? null))
            <p class="text-danger-600 dark:text-danger-400">{{ __('Microsoft says: :detail', ['detail' => $error['detail']]) }}</p>
        @endif
    @endif
</div>
