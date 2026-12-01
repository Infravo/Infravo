const navSelector = '.infravo-segmented > .fi-tabs';
const observedNavs = new WeakSet();
const animatedNavs = new WeakSet();
const lastGeometry = new WeakMap();

const resizeObserver = new ResizeObserver((entries) => {
    entries.forEach((entry) => {
        positionPill(entry.target);
        updateScrollbar(entry.target);
    });
});

function setStyleProperty(nav, name, value) {
    if (nav.style.getPropertyValue(name) !== value) {
        nav.style.setProperty(name, value);
    }
}

function setAttributeIfMissing(nav, name) {
    if (!nav.hasAttribute(name)) {
        nav.setAttribute(name, '');
    }
}

function applyGeometry(nav, geometry) {
    setStyleProperty(nav, '--pill-x', `${geometry.x}px`);
    setStyleProperty(nav, '--pill-w', `${geometry.w}px`);
}

function positionPill(nav) {
    const previous = lastGeometry.get(nav);

    if (previous) {
        applyGeometry(nav, previous);
        setAttributeIfMissing(nav, 'data-pill');

        if (animatedNavs.has(nav)) {
            setAttributeIfMissing(nav, 'data-pill-animated');
        }
    }

    const active = nav.querySelector('.fi-tabs-item.fi-active');

    if (!active || active.offsetWidth === 0) {
        nav.removeAttribute('data-pill');
        nav.removeAttribute('data-pill-animated');
        animatedNavs.delete(nav);
        lastGeometry.delete(nav);

        return;
    }

    const geometry = { x: active.offsetLeft, w: active.offsetWidth };

    lastGeometry.set(nav, geometry);
    applyGeometry(nav, geometry);

    const isFirstPlacement = !nav.hasAttribute('data-pill') && !animatedNavs.has(nav);

    setAttributeIfMissing(nav, 'data-pill');

    if (animatedNavs.has(nav)) {
        setAttributeIfMissing(nav, 'data-pill-animated');
    } else if (isFirstPlacement) {
        requestAnimationFrame(() =>
            requestAnimationFrame(() => {
                animatedNavs.add(nav);
                setAttributeIfMissing(nav, 'data-pill-animated');
            }),
        );
    }
}

/**
 * Tab bars that do not fit scroll sideways. Instead of the native scrollbar, which takes up space, a thin bar floats over
 * the bottom edge and only shows while the pointer is over the tabs (CSS). It can be dragged like a scrollbar.
 */
function updateScrollbar(nav) {
    const overflow = nav.scrollWidth - nav.clientWidth;
    let thumb = nav.querySelector(':scope > .ifv-tabs-scrollbar');

    if (overflow <= 1) {
        thumb?.remove();

        return;
    }

    if (!thumb) {
        thumb = document.createElement('div');
        thumb.className = 'ifv-tabs-scrollbar';
        thumb.setAttribute('aria-hidden', 'true');
        thumb.addEventListener('pointerdown', (event) => startDrag(nav, thumb, event));
        nav.append(thumb);
    }

    const inset = 6;
    const track = nav.clientWidth - inset * 2;
    const width = Math.max(32, Math.round((track * nav.clientWidth) / nav.scrollWidth));
    const x = Math.round(nav.scrollLeft + inset + (track - width) * (nav.scrollLeft / overflow));

    setStyleProperty(thumb, 'width', `${width}px`);
    setStyleProperty(thumb, 'transform', `translateX(${x}px)`);
}

function startDrag(nav, thumb, event) {
    event.preventDefault();
    const startX = event.clientX;
    const startScroll = nav.scrollLeft;
    const ratio = (nav.scrollWidth - nav.clientWidth) / Math.max(1, nav.clientWidth - 12 - thumb.offsetWidth);

    thumb.setPointerCapture(event.pointerId);
    thumb.classList.add('is-dragging');

    const move = (moveEvent) => {
        nav.scrollLeft = startScroll + (moveEvent.clientX - startX) * ratio;
    };
    const stop = () => {
        thumb.classList.remove('is-dragging');
        thumb.removeEventListener('pointermove', move);
        thumb.removeEventListener('pointerup', stop);
        thumb.removeEventListener('pointercancel', stop);
    };

    thumb.addEventListener('pointermove', move);
    thumb.addEventListener('pointerup', stop);
    thumb.addEventListener('pointercancel', stop);
}

function updatePills() {
    document.querySelectorAll(navSelector).forEach((nav) => {
        if (!observedNavs.has(nav)) {
            observedNavs.add(nav);
            nav.setAttribute('wire:ignore.self', '');
            resizeObserver.observe(nav);
            nav.addEventListener('scroll', () => updateScrollbar(nav), { passive: true });
        }

        positionPill(nav);
        updateScrollbar(nav);
    });
}

new MutationObserver(updatePills).observe(document.documentElement, {
    subtree: true,
    childList: true,
    attributes: true,
    attributeFilter: ['class', 'style', 'data-pill', 'data-pill-animated'],
});

window.addEventListener('resize', updatePills);
document.fonts?.ready.then(updatePills);
updatePills();
