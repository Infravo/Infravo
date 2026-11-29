<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    <div class="flex flex-col gap-2">
        @foreach ($getRecord()->splits as $split)
            <x-filament::link :href="\App\Filament\Resources\InvoiceInboxItems\InvoiceInboxItemResource::getUrl('view', ['record' => $split])" icon="heroicon-o-arrow-top-right-on-square">
                {{ $split->original_filename }}
            </x-filament::link>
        @endforeach
    </div>
</x-dynamic-component>
