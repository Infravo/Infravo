/**
 * Floating vertical scrollbars. The native vertical scrollbars are hidden (base.css); a single thin bar is drawn over
 * the scroll area under the pointer, the same style as the tab bars. It takes no space, only shows on hover and can be
 * dragged. Browsers without ::-webkit-scrollbar (Firefox) keep their native thin scrollbar.
 */
const supported = typeof CSS !== 'undefined' && CSS.supports('selector(::-webkit-scrollbar)');
const inset = 4;
let thumb = null;
let active = null;
let dragging = false;

function isRoot(element) {
    return element === document.scrollingElement;
}

function scrollableFrom(node) {
    for (let element = node instanceof Element ? node : node?.parentElement; element; element = element.parentElement) {
        if (element === document.body || element === document.documentElement) {
            break;
        }

        const overflowY = getComputedStyle(element).overflowY;

        if ((overflowY === 'auto' || overflowY === 'scroll') && element.scrollHeight > element.clientHeight + 1) {
            return element;
        }
    }

    const root = document.scrollingElement;

    return root && root.scrollHeight > root.clientHeight + 1 ? root : null;
}

function geometry(element) {
    if (isRoot(element)) {
        return { top: 0, right: document.documentElement.clientWidth, height: window.innerHeight };
    }

    const rect = element.getBoundingClientRect();

    return { top: rect.top + element.clientTop, right: rect.left + element.clientLeft + element.clientWidth, height: element.clientHeight };
}

function update() {
    if (!active || !active.isConnected) {
        setActive(null);

        return;
    }

    const box = geometry(active);
    const overflow = active.scrollHeight - box.height;

    if (overflow <= 1) {
        thumb.classList.remove('is-visible');

        return;
    }

    const track = box.height - inset * 2;
    const height = Math.max(32, Math.round((track * box.height) / active.scrollHeight));
    const y = box.top + inset + (track - height) * Math.min(1, Math.max(0, active.scrollTop / overflow));

    thumb.style.height = `${height}px`;
    thumb.style.transform = `translate(${Math.round(box.right - 4 - inset / 2)}px, ${Math.round(y)}px)`;
    thumb.classList.add('is-visible');
}

function setActive(element) {
    if (dragging) {
        return;
    }

    active = element;

    if (!active) {
        thumb.classList.remove('is-visible');

        return;
    }

    update();
}

function startDrag(event) {
    if (!active) {
        return;
    }

    event.preventDefault();
    const target = active;
    const box = geometry(target);
    const ratio = (target.scrollHeight - box.height) / Math.max(1, box.height - inset * 2 - thumb.offsetHeight);
    const startY = event.clientY;
    const startScroll = target.scrollTop;

    dragging = true;
    thumb.setPointerCapture(event.pointerId);
    thumb.classList.add('is-dragging');

    const move = (moveEvent) => {
        target.scrollTop = startScroll + (moveEvent.clientY - startY) * ratio;
    };
    const stop = () => {
        dragging = false;
        thumb.classList.remove('is-dragging');
        thumb.removeEventListener('pointermove', move);
        thumb.removeEventListener('pointerup', stop);
        thumb.removeEventListener('pointercancel', stop);
    };

    thumb.addEventListener('pointermove', move);
    thumb.addEventListener('pointerup', stop);
    thumb.addEventListener('pointercancel', stop);
}

function init() {
    thumb = document.createElement('div');
    thumb.className = 'ifv-scroll-thumb';
    thumb.setAttribute('aria-hidden', 'true');
    thumb.addEventListener('pointerdown', startDrag);
    document.body.append(thumb);

    document.addEventListener('pointerover', (event) => {
        if (event.pointerType === 'touch' || event.target === thumb) {
            return;
        }

        const element = scrollableFrom(event.target);

        if (element !== active) {
            setActive(element);
        }
    });

    document.documentElement.addEventListener('pointerleave', () => setActive(null));

    document.addEventListener('scroll', (event) => {
        const target = event.target === document ? document.scrollingElement : event.target;

        if (target === active) {
            update();
        }
    }, { capture: true, passive: true });

    window.addEventListener('resize', update);

    // SPA navigation replaces the body; the bar is added again afterwards.
    document.addEventListener('livewire:navigated', () => {
        if (!thumb.isConnected) {
            document.body.append(thumb);
        }

        dragging = false;
        setActive(null);
    });
}

if (supported) {
    if (document.body) {
        init();
    } else {
        document.addEventListener('DOMContentLoaded', init);
    }
}
