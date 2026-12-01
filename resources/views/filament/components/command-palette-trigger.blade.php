{{-- Opens the search panel (filament.components.command-palette); looks like the search field it replaces. --}}
<button
    type="button"
    class="ifv-search-trigger"
    x-data
    x-on:click="$dispatch('open-command-palette')"
    aria-haspopup="dialog"
>
    <x-filament::icon icon="heroicon-o-magnifying-glass" class="ifv-search-trigger-icon" />
    <span class="ifv-search-trigger-label">{{ __('Search') }}</span>
    <kbd class="ifv-search-trigger-key" x-text="/Mac|iPhone|iPad/.test(navigator.platform) ? '⌘K' : 'Ctrl K'"></kbd>
</button>
