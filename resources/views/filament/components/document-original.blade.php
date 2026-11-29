@php
    $document = $getRecord();
    $version = $document->currentVersion();
    $media = $version->media;
    $type = \App\DomainAttachments::previewType($media);
@endphp
<div class="infravo-document-original">
    @if ($type !== 'pdf')
    <div class="mb-4 flex items-center justify-between gap-3">
        <div><p class="font-semibold">{{ $version->filename }}</p><p class="text-sm text-gray-500">{{ __('Original version :number', ['number' => $version->number]) }} · {{ $version->created_at->timezone(config('infravo.timezone'))->format(\App\Locales::dateTimeFormat()) }}</p></div>
        <a class="text-primary-600 text-sm font-semibold" href="{{ \App\DomainAttachments::url($document, $media) }}">{{ __('Download') }}</a>
    </div>
    @endif
    @if ($type === 'pdf')
        <p class="mb-3 text-sm text-gray-500">{{ __('Original version :number', ['number' => $version->number]) }} · {{ $version->created_at->timezone(config('documents.timezone'))->format(\App\Locales::dateTimeFormat()) }}</p>
        @include('filament.components.domain-attachment-preview', ['owner' => $document, 'media' => $media])
    @elseif ($type === 'image')
        <img class="max-h-[36rem] w-full rounded-lg object-contain" src="{{ \App\DomainAttachments::url($document, $media, true) }}" alt="{{ $version->filename }}">
    @elseif ($version->email_body_text !== null)
        <div class="whitespace-pre-wrap break-words text-sm leading-relaxed">{{ $version->email_body_text }}</div>
    @else
        <p class="rounded-lg bg-gray-100 p-4 text-sm dark:bg-gray-800">{{ __('The structured XML original is available for download unchanged.') }}</p>
    @endif
    <details class="mt-4 text-xs text-gray-500"><summary>{{ __('File checksum SHA-256') }}</summary><code class="mt-2 block break-all">{{ $version->sha256 }}</code></details>
</div>
