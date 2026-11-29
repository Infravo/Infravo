<div class="infravo-attachment-preview-content" wire:key="attachment-preview-{{ $media->getKey() }}">
    <div class="infravo-attachment-preview-header">
        <p class="infravo-attachment-preview-name">{{ $media->name }}</p>
        <x-filament::link :href="\App\DomainAttachments::url($owner, $media)" icon="heroicon-o-arrow-down-tray">
            {{ __('Download') }}
        </x-filament::link>
    </div>
    @if (\App\DomainAttachments::previewType($media) === 'image')
        <img
            class="infravo-attachment-preview-image"
            src="{{ \App\DomainAttachments::url($owner, $media, preview: true) }}"
            alt="{{ $media->name }}"
        />
    @else
        <div
            class="infravo-pdf-viewer"
            x-data="infravoPdfPreview(@js(\App\DomainAttachments::url($owner, $media, preview: true)), @js(['loadFailed' => __('The PDF could not be loaded. Please download the file.'), 'pageFailed' => __('This PDF page could not be displayed. Please download the file.')]))"
            x-on:resize.window.debounce.150ms="renderPage()"
            aria-label="{{ __('PDF preview: :name', ['name' => $media->name]) }}"
        >
            <div class="infravo-pdf-toolbar" x-show="pageCount > 0 && !error">
                <x-filament::icon-button icon="heroicon-o-chevron-left" :label="__('Previous page')" x-on:click="previousPage()" x-bind:disabled="pageNumber <= 1" />
                <span role="status" x-text="@js(__('Page :page of :pages')).replace(':pages', pageCount).replace(':page', pageNumber)"></span>
                <x-filament::icon-button icon="heroicon-o-chevron-right" :label="__('Next page')" x-on:click="nextPage()" x-bind:disabled="pageNumber >= pageCount" />
                <x-filament::icon-button icon="heroicon-o-magnifying-glass-minus" :label="__('Zoom out')" x-on:click="zoomOut()" x-bind:disabled="zoom <= 1" />
                <x-filament::icon-button icon="heroicon-o-magnifying-glass-plus" :label="__('Zoom in')" x-on:click="zoomIn()" x-bind:disabled="zoom >= 3" />
            </div>
            <p class="infravo-pdf-status" role="status" x-show="loading || rendering">{{ __('Loading PDF …') }}</p>
            <div class="infravo-attachment-preview-unavailable" x-show="error" x-cloak role="alert">
                <p x-text="error"></p>
                <x-filament::link :href="\App\DomainAttachments::url($owner, $media)">{{ __('Download PDF') }}</x-filament::link>
            </div>
            <div class="infravo-pdf-pages" x-ref="pages" x-show="!error">
                <canvas x-ref="canvas" x-show="ready" role="img" x-bind:aria-label="@js(__('PDF page :page of :pages')).replace(':pages', pageCount).replace(':page', pageNumber)"></canvas>
            </div>
        </div>
    @endif
</div>
