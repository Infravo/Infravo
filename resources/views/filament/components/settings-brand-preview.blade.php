<div class="grid gap-4 sm:grid-cols-2">
    <div class="rounded-xl bg-white p-5 text-gray-950 ring-1 ring-gray-200">
        <p class="mb-4 text-xs font-medium uppercase tracking-wide text-gray-500">{{ __('Saved branding · Light') }}</p>
        @include('filament.components.brand-logo', ['dark' => false])
    </div>
    <div class="rounded-xl bg-gray-900 p-5 text-white ring-1 ring-gray-700">
        <p class="mb-4 text-xs font-medium uppercase tracking-wide text-gray-400">{{ __('Saved branding · Dark') }}</p>
        @include('filament.components.brand-logo', ['dark' => true])
    </div>
</div>
