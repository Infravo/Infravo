@php($invoice = $getRecord())
@if ($invoice->isExtracting())
    <div class="flex items-center gap-3 py-4" role="status" aria-live="polite">
        <x-filament::loading-indicator class="h-5 w-5 text-primary-500" />
        <div>
            <p class="font-medium">{{ $invoice->status === 'received' ? __('Preparing extraction …') : (config('invoices.fields.enabled') ? __('Reading the invoice and assigning details …') : __('Reading the invoice …')) }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('The detected details appear here automatically once processing is complete.') }}</p>
        </div>
    </div>
@elseif ($invoice->status === 'failed')
    <p role="alert" class="py-3 text-sm text-danger-600 dark:text-danger-400">{{ __('Extraction failed. Please try again or check the details manually.') }}</p>
@elseif ($invoice->status === 'ignored')
    <p class="py-3 text-sm text-gray-500">{{ __('This item was ignored.') }}</p>
@endif
