@php($branding = app(\App\ApplicationSettings::class))
<div
    x-cloak
    x-data="{ isDesktop: window.matchMedia('(min-width: 1024px)').matches }"
    x-on:resize.window="isDesktop = window.matchMedia('(min-width: 1024px)').matches"
    class="ifv-brand {{ $branding->customBrand() ? 'ifv-custom-brand-menu' : '' }}"
>
    <button
        type="button"
        class="ifv-brand-toggle"
        aria-label="{{ __('Open menu') }}"
        aria-controls="fi-main-sidebar"
        aria-expanded="false"
        x-bind:aria-label="isDesktop
            ? ($store.fhs.pinned ? @js(__('Close menu')) : @js(__('Open menu and keep it open')))
            : ($store.sidebar.isOpen ? @js(__('Close menu')) : @js(__('Open menu')))"
        x-bind:aria-expanded="$store.sidebar.isOpen.toString()"
        x-effect="isDesktop
            ? $el.setAttribute('aria-pressed', $store.fhs.pinned.toString())
            : $el.removeAttribute('aria-pressed')"
        x-on:pointerdown="if (isDesktop && $el.closest('.fi-sidebar') && ! $store.fhs.pinned) { $store.fhs.peekNow(true) }"
        x-on:click="isDesktop
            ? $store.fhs.togglePin()
            : ($store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open())"
    >
        <span class="ifv-brand-tile" aria-hidden="true">
            <img class="ifv-brand-light" src="{{ $branding->customBrand() ? $branding->markUrl() : $branding->logoUrl() }}" alt="" />
            <img class="ifv-brand-dark" src="{{ $branding->customBrand() ? $branding->markUrl(true) : $branding->logoUrl(true) }}" alt="" />
        </span>
    </button>

    <a class="ifv-brand-home" href="{{ filament()->getHomeUrl() }}" aria-label="{{ $branding->name() }} – Dashboard">
        @if ($branding->customBrand())
            @if ($branding->values()['show_app_name'])
                <span class="ifv-custom-brand-name">{{ $branding->name() }}</span>
            @else
                <span class="ifv-custom-wordmark" aria-hidden="true">
                    <img class="ifv-brand-light" src="{{ $branding->logoUrl() }}" alt="" />
                    <img class="ifv-brand-dark" src="{{ $branding->logoUrl(true) }}" alt="" />
                </span>
            @endif
        @else
            <span class="ifv-brand-name" aria-hidden="true">
                <img class="ifv-brand-light" src="{{ $branding->logoUrl() }}" alt="" />
                <img class="ifv-brand-dark" src="{{ $branding->logoUrl(true) }}" alt="" />
            </span>
        @endif
    </a>
</div>
