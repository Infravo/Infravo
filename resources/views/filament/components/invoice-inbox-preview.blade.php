@php
    $attachment ??= null;
    $file ??= null;
    $primaryFileAction ??= null;
    $splitFileAction ??= null;
    $filename = $attachment ? \App\DomainAttachments::filename($attachment) : ($file?->original_filename ?? $invoice->original_filename);
    $mime = $attachment?->mime_type ?? $file?->mime_type ?? $invoice->mime_type;
    $downloadUrl = $attachment ? \App\InvoiceAttachments::url($invoice, $attachment) : ($file?->url() ?? route('infravo.invoices.original', ['invoice' => $invoice, 'mode' => 'download']));
    $previewUrl = $attachment ? \App\InvoiceAttachments::url($invoice, $attachment, preview: true) : ($file?->url(preview: true) ?? route('infravo.invoices.original', ['invoice' => $invoice, 'mode' => 'preview']));
    $previewKey = $attachment?->getKey() ?? ($file ? 'file-'.$file->id : 'original');
@endphp
<div @class(['infravo-attachment-preview-content', 'infravo-invoice-original' => $attachment === null]) wire:key="invoice-preview-{{ $invoice->getKey() }}-{{ $previewKey }}">
    @if ($attachment || $mime !== 'application/pdf')
        <div class="infravo-attachment-preview-header">
            @if ($file && ! $attachment)
                <div class="infravo-pdf-primary">
                    @if ($invoice->primary_file_id === $file->id)
                        <x-filament::badge color="primary" icon="heroicon-o-document-check" :title="__('Primary document for the invoice details')">{{ __('Primary document') }}</x-filament::badge>
                    @else
                        {{ $primaryFileAction }}
                    @endif
                </div>
            @endif
            @if ($attachment)
                <p class="infravo-attachment-preview-name">{{ $filename }}</p>
            @endif
            @if ($mime !== 'application/pdf')
                <div class="infravo-invoice-file-actions">
                    {{ $splitFileAction }}
                    <x-filament::icon-button tag="a" :href="$downloadUrl" :spa-mode="false" download icon="heroicon-o-arrow-down-tray" :label="__('Download')" />
                </div>
            @endif
        </div>
    @endif
    @if (in_array($mime, ['image/png', 'image/jpeg'], true))
        <img
            class="infravo-attachment-preview-image"
            src="{{ $previewUrl }}"
            alt="{{ $filename }}"
        />
    @elseif ($mime === 'application/pdf')
        <div
            class="infravo-pdf-viewer"
            wire:ignore.self
            x-data="infravoPdfPreview(@js($previewUrl), @js(['loadFailed' => __('The PDF could not be loaded. Please download the file.'), 'pageFailed' => __('This PDF page could not be displayed. Please download the file.')]))"
            x-on:resize.window.debounce.150ms="renderPage()"
            aria-label="{{ __('PDF preview: :name', ['name' => $filename]) }}"
        >
            <div class="infravo-pdf-toolbar infravo-invoice-pdf-toolbar">
                <div class="infravo-pdf-primary">
                    @if ($file && ! $attachment)
                        @if ($invoice->primary_file_id === $file->id)
                            <x-filament::badge color="primary" icon="heroicon-o-document-check" :title="__('Primary document for the invoice details')">{{ __('Primary document') }}</x-filament::badge>
                        @else
                            {{ $primaryFileAction }}
                        @endif
                    @endif
                </div>
                <div class="infravo-pdf-pagination" wire:ignore x-show="pageCount > 0 && !error">
                    <x-filament::icon-button icon="heroicon-o-chevron-left" :label="__('Previous page')" x-on:click="previousPage()" x-bind:disabled="pageNumber <= 1" />
                    <span role="status" x-text="@js(__('Page :page of :pages')).replace(':pages', pageCount).replace(':page', pageNumber)"></span>
                    <x-filament::icon-button icon="heroicon-o-chevron-right" :label="__('Next page')" x-on:click="nextPage()" x-bind:disabled="pageNumber >= pageCount" />
                    <x-filament::icon-button icon="heroicon-o-magnifying-glass-minus" :label="__('Zoom out')" x-on:click="zoomOut()" x-bind:disabled="zoom <= 1" />
                    <x-filament::icon-button icon="heroicon-o-magnifying-glass-plus" :label="__('Zoom in')" x-on:click="zoomIn()" x-bind:disabled="zoom >= 3" />
                </div>
                <div class="infravo-invoice-file-actions">
                    {{ $splitFileAction }}
                    <x-filament::icon-button tag="a" :href="$downloadUrl" :spa-mode="false" download icon="heroicon-o-arrow-down-tray" :label="__('Download')" />
                </div>
            </div>
            <p class="infravo-pdf-status" wire:ignore role="status" x-show="loading || rendering">{{ __('Loading PDF …') }}</p>
            <div class="infravo-attachment-preview-unavailable" wire:ignore x-show="error" x-cloak role="alert">
                <p x-text="error"></p>
            </div>
            <div class="infravo-pdf-pages" wire:ignore x-ref="pages" x-show="!error">
                <canvas x-ref="canvas" x-show="ready" role="img" x-bind:aria-label="@js(__('PDF page :page of :pages')).replace(':pages', pageCount).replace(':page', pageNumber)"></canvas>
            </div>
        </div>
    @else
        <p class="text-sm text-gray-500">{{ __('This file is available for download. XML documents can be compared with the detected details.') }}</p>
    @endif
</div>
