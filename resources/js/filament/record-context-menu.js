(() => {
    const decode = (value) => JSON.parse(new TextDecoder().decode(
        Uint8Array.from(atob(value), (character) => character.charCodeAt(0)),
    ));

    const encode = (value) => btoa(Array.from(
        new TextEncoder().encode(JSON.stringify(value)),
        (byte) => String.fromCharCode(byte),
    ).join(''));

    const prepareRow = (target) => {
        if (!(target instanceof Element)) return;

        const row = target.closest('.fi-ta-row, .fi-ta-record');
        const table = row?.closest('[data-infravo-context-menu]');
        const component = table?.closest('[wire\\:id]');
        const recordKey = row?.getAttribute('wire:key')?.match(/\.table\.records\.(.+)$/)?.[1];

        if (!table || !component || !recordKey) return;

        const owner = `${component.getAttribute('wire:id')}|${recordKey}`;
        const items = [];
        const actionKeys = new Set();

        // Native clicks preserve URLs, modals and authorization, including
        // actions whose dropdown panel is rendered outside its table row.
        document.querySelectorAll('[data-infravo-context-owner]').forEach((action) => {
            if (action.dataset.infravoContextOwner !== owner
                || action.matches(':disabled, [aria-disabled="true"]')) return;

            const item = decode(action.dataset.infravoContextItem).items[0];
            const actionKey = action.dataset.infravoContextKey;
            if (!actionKey || actionKeys.has(actionKey)) return;

            // Keep an open menu bound to its original row even when the pointer
            // moves over another row or Livewire replaces the native actions.
            items.push({...item, action: actionKey});
            actionKeys.add(actionKey);
        });

        table.dataset.filamentRightClickRecordConfig = encode({version: 1, target: 'record', items});
    };

    document.addEventListener('pointerover', (event) => prepareRow(event.target), true);
    document.addEventListener('focusin', (event) => prepareRow(event.target), true);
    document.addEventListener('contextmenu', (event) => prepareRow(event.target), true);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
            prepareRow(event.target);
        }
    }, true);

    document.addEventListener('click', (event) => {
        const item = event.target instanceof Element
            ? event.target.closest('.fi-right-click-menu-item[data-action]')
            : null;
        if (!item) return;

        const action = Array.from(document.querySelectorAll('[data-infravo-context-key]'))
            .find((candidate) => candidate.dataset.infravoContextKey === item.dataset.action);
        event.preventDefault();
        event.stopImmediatePropagation();
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));

        if (action?.isConnected && !action.matches(':disabled, [aria-disabled="true"]')) {
            action.click();
        }
    }, true);
})();
