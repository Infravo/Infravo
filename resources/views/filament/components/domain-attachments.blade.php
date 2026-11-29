<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    <ul class="infravo-attachments" role="list">
        @forelse ($getState() ?? [] as $media)
            @php
                $previewType = \App\DomainAttachments::previewType($media);
                $icon = match ($previewType) {
                    'image' => 'heroicon-o-photo',
                    'pdf' => 'heroicon-o-document-text',
                    default => 'heroicon-o-document',
                };
            @endphp
            <li class="infravo-attachment-row" wire:key="attachment-{{ $media->getKey() }}">
                <x-filament::icon :icon="$icon" class="infravo-attachment-type-icon" aria-hidden="true" />
                <span class="infravo-attachment-name" title="{{ $media->name }}">
                    <span class="sr-only">{{ match ($previewType) { 'image' => __('Image:'), 'pdf' => __('PDF:'), default => __('File:') } }}</span>
                    {{ $media->name }}
                </span>
                <div class="infravo-attachment-actions">
                    @if ($previewType !== null)
                        @php($previewAction = $getAction('previewAttachment')(['media_id' => $media->getKey()]))
                        {{ $previewAction->label(__('Preview: :name', ['name' => $media->name])) }}
                    @endif
                    <x-filament::icon-button
                        tag="a"
                        :href="\App\DomainAttachments::url($getRecord(), $media)"
                        icon="heroicon-o-arrow-down-tray"
                        color="primary"
                        :label="__('Download: :name', ['name' => $media->name])"
                        :tooltip="__('Download')"
                    />
                </div>
            </li>
        @empty
            <li class="infravo-attachments-empty">{{ __('No attachments') }}</li>
        @endforelse
    </ul>
</x-dynamic-component>
