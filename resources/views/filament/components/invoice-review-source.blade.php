@if ($this->inboxItemId !== null)
    @php($invoice = \App\Models\InvoiceInboxItem::findOrFail($this->inboxItemId))
    @php(\Illuminate\Support\Facades\Gate::authorize('view', $invoice))
    <x-filament::section :heading="__('Original from the invoice inbox')">
        <p class="mb-3 text-sm text-gray-500">{{ __('Detected details are suggestions. Please check amounts, deadlines and assignment against the original.') }}</p>
        @include('filament.components.invoice-field-mapping', ['invoice' => $invoice])
        @include('filament.components.invoice-inbox-preview', ['invoice' => $invoice])
    </x-filament::section>
@endif
