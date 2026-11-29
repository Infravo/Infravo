@php($accent = app(\App\ApplicationSettings::class)->accentHex())
<div class="rounded-xl bg-white p-5 text-gray-950 ring-1 ring-gray-200">
    <p class="mb-3 text-xs font-medium uppercase tracking-wide text-gray-500">{{ __('Document header preview · saved colour') }}</p>
    @include('filament.components.brand-logo', ['dark' => false])
    <div class="mt-3" style="height: 3px; background: {{ $accent }};" role="presentation"></div>
</div>
