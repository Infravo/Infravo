@php($branding = app(\App\ApplicationSettings::class))
@php($dark = $dark ?? false)
@if ($branding->customBrand() && $branding->hasOwnLogo())
    <span class="ifv-custom-brand" style="display:inline-flex;flex-direction:column;align-items:flex-start;gap:0.125rem;max-width:100%">
        <img src="{{ $branding->logoUrl($dark) }}" alt="{{ $branding->name() }}" style="height:2rem;max-width:12rem;object-fit:contain;object-position:left center" />
        @if ($branding->showsNameBelowLogo())
            <span style="max-width:12rem;font-size:0.75rem;line-height:1rem;font-weight:500;color:{{ $dark ? '#a1a1aa' : '#71717a' }};white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $branding->name() }}</span>
        @endif
    </span>
@elseif ($branding->customBrand())
    <span class="ifv-custom-brand" style="display:inline-flex;align-items:center;gap:0.6rem;max-width:100%;height:2rem">
        <img src="{{ $branding->iconUrl() }}" alt="" style="height:2rem;max-width:12rem;object-fit:contain" />
        @if ($branding->values()['show_app_name'])
            <span style="font-weight:700;font-size:1.25rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $branding->name() }}</span>
        @endif
    </span>
@else
    <img src="{{ $branding->logoUrl($dark) }}" alt="{{ $branding->name() }}" style="height:2rem" />
@endif
