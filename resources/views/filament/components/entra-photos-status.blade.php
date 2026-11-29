@php($status = \Illuminate\Support\Facades\Cache::get('entra:photos'))
<div wire:poll.15s class="text-sm text-gray-600 dark:text-gray-400">
    @if ($status['error'] ?? null)
        <p role="status" class="mb-1 text-danger-600 dark:text-danger-400">{{ __('The last profile photo sync failed: :error', ['error' => $status['error']]) }}</p>
    @endif
    @if ($status)
        {{ __('Profile photos last synced: :date · :checked checked · :updated applied · :removed removed', ['date' => \Illuminate\Support\Carbon::parse($status['at'])->timezone('Europe/Berlin')->format(\App\Locales::dateTimeFormat()), 'checked' => $status['checked'], 'updated' => $status['updated'], 'removed' => $status['removed']]) }}
    @else
        {{ __('Profile photos have not been synced yet. Signing in with SSO applies your own photo automatically.') }}
    @endif
</div>
