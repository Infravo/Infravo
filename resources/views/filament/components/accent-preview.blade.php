@php
    $branding = app(\App\ApplicationSettings::class);
    $accent = $branding->accentHex();
@endphp
<div class="rounded-xl bg-white p-5 text-gray-950 ring-1 ring-gray-200">
    <p class="mb-3 text-xs font-medium uppercase tracking-wide text-gray-500">{{ __('Document header preview · saved colour') }}</p>
    {{-- Same header as the handover protocol (PDF): the light logo, optionally the app name below it. --}}
    <img src="{{ $branding->logoUrl() }}" alt="{{ $branding->name() }}" style="height:2.125rem;max-width:14rem;object-fit:contain;object-position:left center" />
    @if ($branding->values()['show_app_name_documents'])
        <p class="mt-1 text-xs text-gray-500">{{ $branding->name() }}</p>
    @endif
    <div class="mt-3" style="height: 3px; background: {{ $accent }};" role="presentation"></div>
</div>
