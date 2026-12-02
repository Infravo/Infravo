@php
    $branding = app(\App\ApplicationSettings::class);
    $logoInMenu = $branding->menuShowsLogo();
    $iconAndName = $branding->menuShowsIconAndName();
@endphp
{{-- The whole brand is the menu button: on desktop it collapses the menu to the icon rail and expands it again, on phones it opens the menu. --}}
<div
    x-cloak
    x-data="{ isDesktop: window.matchMedia('(min-width: 1024px)').matches }"
    x-on:resize.window="isDesktop = window.matchMedia('(min-width: 1024px)').matches"
    @class(['ifv-brand', 'ifv-custom-brand-menu' => $branding->customBrand(), 'ifv-logo-brand' => $logoInMenu])
>
    <button
        type="button"
        class="ifv-brand-toggle"
        aria-label="{{ __('Open menu') }}"
        aria-controls="fi-main-sidebar"
        aria-expanded="false"
        x-bind:aria-label="isDesktop
            ? ($store.fhs.pinned ? @js(__('Collapse menu')) : @js(__('Expand menu and keep it open')))
            : ($store.sidebar.isOpen ? @js(__('Close menu')) : @js(__('Open menu')))"
        x-bind:title="isDesktop ? ($store.fhs.pinned ? @js(__('Collapse menu')) : @js(__('Expand menu and keep it open'))) : null"
        x-bind:aria-expanded="$store.sidebar.isOpen.toString()"
        x-effect="isDesktop
            ? $el.setAttribute('aria-pressed', $store.fhs.pinned.toString())
            : $el.removeAttribute('aria-pressed')"
        {{-- On the collapsed rail the hover sidebar swallows the first click to only peek; peeking on press lets the click pin the menu. --}}
        x-on:pointerdown="if (isDesktop && $el.closest('.fi-sidebar') && ! $store.fhs.pinned) { $store.fhs.peekNow(true) }"
        x-on:click="isDesktop
            ? $store.fhs.togglePin()
            : ($store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open())"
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
