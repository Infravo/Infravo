@php($settings = app(\App\ApplicationSettings::class))
<div style="display:flex;align-items:flex-end;gap:1rem">
    <figure style="display:flex;flex-direction:column;align-items:center;gap:.25rem">
        <img src="{{ $settings->webAppIconUrl(192) }}" alt="" style="width:6rem;height:6rem;border-radius:1.25rem" />
        <figcaption class="text-xs text-gray-500 dark:text-gray-400">{{ __('Current icon') }}</figcaption>
    </figure>
    <figure style="display:flex;flex-direction:column;align-items:center;gap:.25rem">
        <img src="{{ $settings->webAppIconUrl(180) }}" alt="" style="width:3.5rem;height:3.5rem;border-radius:.8rem" />
        <figcaption class="text-xs text-gray-500 dark:text-gray-400">iOS</figcaption>
    </figure>
</div>
