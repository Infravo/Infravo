{{--
    Search as a command panel: opened from the sidebar button or with Cmd/Ctrl+K, closed with Esc or a click outside.
    It hosts Filament's global search component, so results, permissions and keyboard navigation stay Filament's.
--}}
<div
    x-data="{
        open: false,
        show() {
            this.open = true
            // After the focus trap has set its initial focus.
            setTimeout(() => {
                const input = this.$refs.panel.querySelector('input[type=search]')
                input?.focus()
                input?.select()
            }, 50)
        },
        hide() {
            this.open = false
        },
    }"
    x-on:open-command-palette.window="show()"
    x-on:keydown.window="if (($event.metaKey || $event.ctrlKey) && ! $event.altKey && $event.key.toLowerCase() === 'k') { $event.preventDefault(); open ? hide() : show() }"
    x-on:keydown.escape.window.capture="if (open) { $event.stopPropagation(); hide() }"
    x-on:livewire:navigate.window="hide()"
    class="ifv-command-palette"
>
    <div x-show="open" x-cloak x-transition.opacity.duration.150ms class="ifv-command-palette-backdrop" x-on:click="hide()"></div>

    <div
        x-show="open"
        x-cloak
        x-trap.noscroll="open"
        x-transition:enter="ifv-command-palette-enter"
        x-transition:enter-start="ifv-command-palette-enter-start"
        x-ref="panel"
        role="dialog"
        aria-modal="true"
        aria-label="{{ __('Search') }}"
        class="ifv-command-palette-panel"
    >
        @livewire(\Filament\Livewire\GlobalSearch::class)

        <p class="ifv-command-palette-hint">{{ __('Arrow keys to move · Enter to open · Esc to close') }}</p>
    </div>
</div>
