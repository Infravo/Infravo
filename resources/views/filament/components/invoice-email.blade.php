@php($invoice = $getRecord())
<div @if ($invoice->email_body_text === null && $invoice->isExtracting()) wire:poll.4s="refreshExtraction" @endif class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-2">
            @if ($invoice->isEmailOriginal())
                <x-filament::badge color="gray">{{ __('Primary document') }}</x-filament::badge>
            @else
                {{ $getAction('selectMessagePrimary') }}
            @endif
        </div>
        @if (filled($invoice->email_sha256))
            <a href="{{ route('infravo.invoices.message', ['invoice' => $invoice]) }}" download class="text-sm font-semibold text-primary-600 dark:text-primary-400">{{ __('Download e-mail') }}</a>
        @endif
    </div>
    <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900">
        <dl class="mb-4 grid gap-1 border-b border-gray-200 pb-4 text-sm dark:border-gray-700">
            <div><dt class="inline text-gray-500">{{ __('From:') }} </dt><dd class="inline">{{ $invoice->sender }}</dd></div>
            <div><dt class="inline text-gray-500">{{ __('Subject:') }} </dt><dd class="inline">{{ $invoice->subject }}</dd></div>
            <div><dt class="inline text-gray-500">{{ __('Received:') }} </dt><dd class="inline">{{ $invoice->received_at?->timezone(config('documents.timezone'))->format(\App\Locales::dateTimeFormat()) }}</dd></div>
        </dl>
        @if ($invoice->email_error)
            <p role="status" class="text-sm text-gray-500">{{ $invoice->email_error }}</p>
        @elseif ($invoice->email_body_text === null)
            <p role="status" class="text-sm text-gray-500">{{ $invoice->isExtracting() ? __('Loading e-mail message …') : __('The message has not been read yet. Please extract it again.') }}</p>
        @elseif (blank($invoice->email_body_text))
            <p class="text-sm text-gray-500">{{ __('This e-mail has no readable message text.') }}</p>
        @else
            <div class="whitespace-pre-wrap break-words text-sm leading-relaxed">{{ $invoice->email_body_text }}</div>
        @endif
    </div>
</div>
