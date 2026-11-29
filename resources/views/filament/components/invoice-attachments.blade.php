<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    <ul class="infravo-attachments" role="list">
        @forelse ($getState() ?? [] as $media)
            @php
                $type = \App\DomainAttachments::previewType($media);
                $filename = \App\DomainAttachments::filename($media);
                $icon = match ($type) {
                    'image' => 'heroicon-o-photo',
                    'pdf' => 'heroicon-o-document-text',
                    default => 'heroicon-o-document',
                };
            @endphp
            <li class="infravo-attachment-row" wire:key="invoice-embedded-{{ $media->getKey() }}">
                <x-filament::icon :icon="$icon" class="infravo-attachment-type-icon" aria-hidden="true" />
                <span class="infravo-attachment-name" title="{{ $filename }}">{{ $filename }}</span>
                <div class="infravo-attachment-actions">
                    @if ($type !== null)
                        {{ $getAction('previewInvoiceAttachment')(['media_id' => $media->getKey()])->label(__('Preview: :name', ['name' => $filename])) }}
                    @endif
                    <x-filament::icon-button tag="a" :href="\App\InvoiceAttachments::url($getRecord(), $media)"
                        :spa-mode="false" download icon="heroicon-o-arrow-down-tray" color="primary"
                        :label="__('Download: :name', ['name' => $filename])" :tooltip="__('Download')" />
                </div>
            </li>
        @empty
            <li class="infravo-attachments-empty">
                @if (isset($file) && in_array($file->attachments_status, ['pending', 'processing'], true))
                    <span role="status">{{ __('Reading embedded attachments …') }}</span>
                @else
                    {{ __('No embedded attachments') }}
                @endif
            </li>
        @endforelse
    </ul>
    @foreach (isset($file) ? ($file->attachment_warnings ?? []) : ($getRecord()->suggested_data['_attachment_warnings'] ?? []) as $warning)
        <p role="alert" class="text-sm text-warning-600 dark:text-warning-400">{{ $warning }}</p>
    @endforeach
</x-dynamic-component>
