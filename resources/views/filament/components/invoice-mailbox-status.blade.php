@php($mailboxStatus = app(\App\InvoiceMailbox::class)->status())
<div class="rounded-lg bg-gray-50 p-3 text-sm dark:bg-gray-800">
    <p class="font-medium">{{ $mailboxStatus['enabled'] ? __('Automatic retrieval enabled') : __('Automatic retrieval disabled') }}</p>
    <p class="mt-1 text-gray-500 dark:text-gray-400">{{ __('Last successful retrieval: :date', ['date' => $mailboxStatus['synced_at'] ? \Carbon\Carbon::parse($mailboxStatus['synced_at'])->timezone(config('app.timezone'))->format(\App\Locales::dateTimeFormat()) : __('Not yet')]) }}</p>
    @if ($mailboxStatus['error'])<p class="mt-2 text-danger-600 dark:text-danger-400">{{ $mailboxStatus['error'] }}</p>@endif
</div>
