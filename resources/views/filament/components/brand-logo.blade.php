@php($branding = app(\App\ApplicationSettings::class))
@php($dark = $dark ?? false)
@if ($branding->customBrand())
    <span class="ifv-custom-brand" style="display:inline-flex;align-items:center;gap:0.6rem;max-width:100%;height:2rem">
        <img src="{{ filled($branding->values()['logo_light']) || filled($branding->values()['logo_dark']) ? $branding->logoUrl($dark) : $branding->iconUrl() }}" alt="" style="height:2rem;max-width:12rem;object-fit:contain" />
        @if ($branding->values()['show_app_name'])
            <span style="font-weight:700;font-size:1.25rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $branding->name() }}</span>
        @endif
    </span>
@else
    <img src="{{ $branding->logoUrl($dark) }}" alt="{{ $branding->name() }}" style="height:2rem" />
@endif
