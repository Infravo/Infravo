@php
    $branding = app(\App\ApplicationSettings::class);
    $logoInMenu = $branding->menuShowsLogo();
    $iconAndName = $branding->menuShowsIconAndName();
@endphp
{{-- The whole brand is the menu button: on desktop it collapses the menu to the icon bar and expands it again, on phones it opens the menu. --}}
<div
    x-cloak
    @class(['ifv-brand', 'ifv-custom-brand-menu' => $branding->customBrand(), 'ifv-logo-brand' => $logoInMenu])
>
    <button
        type="button"
        class="ifv-brand-toggle"
        aria-label="{{ __('Collapse menu') }}"
        aria-controls="fi-main-sidebar"
        aria-expanded="true"
        x-bind:aria-label="$store.sidebar.isMobile
            ? ($store.sidebar.isOpen ? @js(__('Close menu')) : @js(__('Open menu')))
            : ($store.sidebar.isOpen ? @js(__('Collapse menu')) : @js(__('Expand menu')))"
        x-bind:title="$store.sidebar.isMobile ? null : ($store.sidebar.isOpen ? @js(__('Collapse menu')) : @js(__('Expand menu')))"
        x-bind:aria-expanded="$store.sidebar.isOpen.toString()"
        x-on:click="$store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open()"
    >
        <span class="ifv-brand-mark" aria-hidden="true">
            <span class="ifv-brand-tile">
                @if ($iconAndName)
                    <img src="{{ $branding->iconUrl() }}" alt="" />
                @else
                    <img class="ifv-brand-light" src="{{ $branding->customBrand() ? $branding->markUrl() : $branding->logoUrl() }}" alt="" />
                    <img class="ifv-brand-dark" src="{{ $branding->customBrand() ? $branding->markUrl(true) : $branding->logoUrl(true) }}" alt="" />
                @endif
            </span>
        </span>

        <span class="ifv-brand-label" aria-hidden="true">
            @if ($logoInMenu)
                <span class="ifv-custom-wordmark">
                    <img class="ifv-brand-light" src="{{ $branding->logoUrl() }}" alt="" />
                    <img class="ifv-brand-dark" src="{{ $branding->logoUrl(true) }}" alt="" />
                    @if ($branding->showsNameBelowLogo())
                        <span class="ifv-brand-caption">{{ $branding->name() }}</span>
                    @endif
                </span>
            @elseif ($branding->customBrand())
                @if ($iconAndName || $branding->values()['show_app_name'])
                    <span class="ifv-custom-brand-name">{{ $branding->name() }}</span>
                @endif
            @else
                <span class="ifv-brand-name">
                    <img class="ifv-brand-light" src="{{ $branding->logoUrl() }}" alt="" />
                    <img class="ifv-brand-dark" src="{{ $branding->logoUrl(true) }}" alt="" />
                </span>
            @endif
        </span>

        @if ($logoInMenu)
            <span class="ifv-brand-menu-icon" aria-hidden="true">
                <x-filament::icon icon="heroicon-o-bars-3" />
            </span>
        @endif
    </button>
</div>
