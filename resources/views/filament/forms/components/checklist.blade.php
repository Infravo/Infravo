@php
    $statePath = $getStatePath();
    $isDisabled = $isDisabled();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        x-data="{
            items: $wire.$entangle(@js($statePath)),
            draft: '',
            max: @js($getMaxItems()),
            newId() {
                return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
                    const random = (Math.random() * 16) | 0
                    return (character === 'x' ? random : (random & 3) | 8).toString(16)
                })
            },
            add() {
                const title = this.draft.trim()
                if (title === '' || this.items.length >= this.max) {
                    return
                }
                this.items = [...this.items, { id: this.newId(), title, is_completed: false }]
                this.draft = ''
            },
            remove(id) {
                this.items = this.items.filter((item) => item.id !== id)
            },
            reorder(ids) {
                const byId = new Map(this.items.map((item) => [String(item.id), item]))
                this.items = ids.map((id) => byId.get(String(id))).filter(Boolean)
            },
        }"
        class="infravo-checklist grid gap-2"
    >
        <ul
            x-show="items.length > 0"
            x-cloak
            @unless ($isDisabled) x-sortable x-on:end.stop="reorder($event.target.sortable.toArray())" @endunless
            class="grid gap-1"
        >
            <template x-for="item in items" x-bind:key="item.id">
                <li
                    x-bind:x-sortable-item="item.id"
                    class="group flex items-center gap-2 rounded-lg px-1 py-0.5 hover:bg-gray-100 dark:hover:bg-white/5"
                >
                    @unless ($isDisabled)
                        <button
                            type="button"
                            x-sortable-handle
                            aria-label="{{ __('Move item') }}"
                            class="cursor-grab text-gray-400 hover:text-gray-600 dark:hover:text-gray-300"
                        >
                            <x-filament::icon icon="heroicon-m-bars-2" class="size-4" />
                        </button>
                    @endunless

                    <x-filament::input.checkbox
                        x-model="item.is_completed"
                        x-bind:aria-label="@js(__('Done: :item')).replace(':item', item.title)"
                        :disabled="$isDisabled"
                    />

                    <input
                        type="text"
                        x-model="item.title"
                        x-on:keydown.enter.prevent="$refs.draft?.focus()"
                        maxlength="255"
                        aria-label="{{ __('Checklist item') }}"
                        @disabled($isDisabled)
                        x-bind:class="item.is_completed ? 'text-gray-400 line-through dark:text-gray-500' : 'text-gray-950 dark:text-white'"
                        class="min-w-0 flex-1 rounded-md border-0 bg-transparent px-2 py-1 text-sm outline-none focus:bg-gray-100 focus:ring-0 dark:focus:bg-white/10"
                    />

                    @unless ($isDisabled)
                        <button
                            type="button"
                            x-on:click="remove(item.id)"
                            aria-label="{{ __('Remove item') }}"
                            class="text-gray-400 opacity-0 transition hover:text-danger-600 focus:opacity-100 group-hover:opacity-100"
                        >
                            <x-filament::icon icon="heroicon-m-x-mark" class="size-4" />
                        </button>
                    @endunless
                </li>
            </template>
        </ul>

        @unless ($isDisabled)
            <x-filament::input.wrapper>
                <x-filament::input
                    type="text"
                    x-ref="draft"
                    x-model="draft"
                    x-on:keydown.enter.prevent="add()"
                    x-on:blur="add()"
                    maxlength="255"
                    :placeholder="__('New item: type and press Enter')"
                />
            </x-filament::input.wrapper>
        @endunless
    </div>
</x-dynamic-component>
