<div>
    @php
        use Filament\Enums\GlobalSearchPosition;
        use Illuminate\Support\Facades\Vite;

        $navigation = filament()->getNavigation();
        $isRtl = __('filament-panels::layout.direction') === 'rtl';
        $isSidebarCollapsibleOnDesktop = filament()->isSidebarCollapsibleOnDesktop();
        $isSidebarFullyCollapsibleOnDesktop = filament()->isSidebarFullyCollapsibleOnDesktop();
        $hasNavigation = filament()->hasNavigation();
        $hasTopbar = filament()->hasTopbar();
        $hasTenantMenu = filament()->hasTenancy() && filament()->hasTenantMenu();
        $hasGlobalSearchInSidebar = filament()->isGlobalSearchEnabled() && filament()->getGlobalSearchPosition() === GlobalSearchPosition::Sidebar;
        $isAuthenticated = filament()->auth()->check();
        $hasDatabaseNotificationsInSidebar = $isAuthenticated && filament()->hasDatabaseNotifications() && filament()->getDatabaseNotificationsPosition() === \Filament\Enums\DatabaseNotificationsPosition::Sidebar;
        $hasUserMenuInSidebar = $isAuthenticated && filament()->hasUserMenu() && filament()->getUserMenuPosition() === \Filament\Enums\UserMenuPosition::Sidebar;

        $cspNonce = Vite::cspNonce();
    @endphp

    {{-- format-ignore-start --}}
    <div
        x-data="filamentSidebar({
            hasTopNavigation: @js(filament()->hasTopNavigation()),
            isSidebarCollapsibleOnDesktop: @js($isSidebarCollapsibleOnDesktop),
            isSidebarFullyCollapsibleOnDesktop: @js($isSidebarFullyCollapsibleOnDesktop),
        })"
        @if ($isSidebarCollapsibleOnDesktop || $isSidebarFullyCollapsibleOnDesktop)
            x-cloak
        @else
            x-cloak="-lg"
        @endif
        x-bind:class="{ 'fi-sidebar-open': $store.sidebar.isOpen }"
        x-bind:inert="isHidden"
        x-effect="focusInitialNavigation()"
        x-on:keydown.tab="handleTab($event)"
        x-on:keydown.escape.document="handleEscape($event)"
        id="fi-main-sidebar"
        class="fi-sidebar fi-main-sidebar"
    >
        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_START) }}

        <div class="fi-sidebar-header-ctn">
            <header
                class="fi-sidebar-header"
            >
                {{-- No collapse chevrons: the brand (SIDEBAR_LOGO_BEFORE) is the button that collapses and expands the menu. --}}
                {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_LOGO_BEFORE) }}

                <div
                    @if ($isSidebarCollapsibleOnDesktop || $isSidebarFullyCollapsibleOnDesktop)
                        x-show="$store.sidebar.isOpen"
                    @endif
                    class="fi-sidebar-header-logo-ctn"
                >
                    @if ($homeUrl = filament()->getHomeUrl())
                        <a {{ \Filament\Support\generate_href_html($homeUrl) }}>
                            <x-filament-panels::logo />
                        </a>
                    @else
                        <x-filament-panels::logo />
                    @endif
                </div>

                {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_LOGO_AFTER) }}

                @if ($hasDatabaseNotificationsInSidebar)
                    {{-- The bell sits at the right end of the header, next to the brand that collapses the menu. --}}
                    <div class="ifv-sidebar-notifications" x-show="$store.sidebar.isOpen">
                        @livewire(filament()->getDatabaseNotificationsLivewireComponent(), [
                            'lazy' => filament()->hasLazyLoadedDatabaseNotifications(),
                            'position' => \Filament\Enums\DatabaseNotificationsPosition::Topbar,
                        ])
                    </div>
                @endif
            </header>
        </div>

        @if ($hasTenantMenu || $hasGlobalSearchInSidebar)
            <div
                @if ((! $hasTenantMenu) && ($isSidebarCollapsibleOnDesktop || $isSidebarFullyCollapsibleOnDesktop))
                    x-show="$store.sidebar.isOpen"
                @endif
                class="fi-sidebar-header-controls"
            >
                @if ($hasTenantMenu)
                    <x-filament-panels::tenant-menu />
                @endif

                @if ($hasGlobalSearchInSidebar)
                    <div class="ifv-sidebar-tools">
                        <div class="ifv-sidebar-search">
                            @include('filament.components.command-palette-trigger')
                        </div>
                    </div>
                @endif
            </div>
        @endif

        <nav
            aria-label="{{ __('filament-panels::layout.navigation.label') }}"
            class="fi-sidebar-nav"
        >
            {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_NAV_START) }}

            <ul class="fi-sidebar-nav-groups">
                @foreach ($navigation as $group)
                    @php
                        $isGroupActive = $group->isActive();
                        $isGroupCollapsible = $group->isCollapsible();
                        $groupIcon = $group->getIcon();
                        $groupItems = $group->getItems();
                        $groupLabel = $group->getLabel();
                        $groupExtraSidebarAttributeBag = $group->getExtraSidebarAttributeBag();
                    @endphp

                    <x-filament-panels::sidebar.group
                        :active="$isGroupActive"
                        :collapsible="$isGroupCollapsible"
                        :icon="$groupIcon"
                        :items="$groupItems"
                        :label="$groupLabel"
                        :attributes="\Filament\Support\prepare_inherited_attributes($groupExtraSidebarAttributeBag)"
                    />
                @endforeach
            </ul>

            <script @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
                if (! window.Alpine?.store('sidebar')) {
                    let collapsedGroups = JSON.parse(
                        localStorage.getItem('filament:sidebar:collapsed_groups'),
                    )

                    if (collapsedGroups === null || collapsedGroups === 'null') {
                        collapsedGroups = @js(
                            collect($navigation)
                                ->filter(fn (\Filament\Navigation\NavigationGroup $group): bool => $group->isCollapsed())
                                ->map(fn (\Filament\Navigation\NavigationGroup $group): ?string => ($label = $group->getLabel()) instanceof \Illuminate\Contracts\Support\Htmlable ? $label->toHtml() : $label)
                                ->values()
                                ->all()
                        )

                        localStorage.setItem(
                            'filament:sidebar:collapsed_groups',
                            JSON.stringify(collapsedGroups),
                        )
                    }

                    document.currentScript
                        .closest('nav')
                        .querySelectorAll('.fi-sidebar-group')
                        .forEach((group) => {
                            if (! collapsedGroups.includes(group.dataset.groupLabel)) {
                                return
                            }

                            // Hide collapsed groups before Alpine initializes to avoid a flash.
                            group.querySelector('.fi-sidebar-group-items').style.display = 'none'
                            group.classList.add('fi-collapsed')
                        })
                }
            </script>

            {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_NAV_END) }}

            @if ($hasUserMenuInSidebar)
                <div class="fi-sidebar-footer">
                    <x-filament-panels::user-menu />
                </div>
            @endif
        </nav>

        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::SIDEBAR_FOOTER) }}
    </div>
    {{-- format-ignore-end --}}

    <x-filament-actions::modals />
</div>
