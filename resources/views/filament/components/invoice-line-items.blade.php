<div class="space-y-3">
    @foreach ($getRecord()->suggested_data['line_items'] ?? [] as $line)
        <div class="flex items-start justify-between gap-4 text-sm">
            <div><p class="font-medium">{{ $line['name'] ?? __('Item without description') }}</p><p class="text-gray-500">{{ __('Quantity: :quantity', ['quantity' => $line['quantity'] ?? __('Please check')]) }}</p></div>
            <span>{{ $line['net'] ?? '—' }} {{ $getRecord()->suggested_data['source_currency'] ?? '' }}</span>
        </div>
    @endforeach
</div>
