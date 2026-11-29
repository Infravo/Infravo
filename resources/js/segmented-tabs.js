const navSelector = '.infravo-segmented > .fi-tabs';
const observedNavs = new WeakSet();
const animatedNavs = new WeakSet();
const lastGeometry = new WeakMap();

const resizeObserver = new ResizeObserver((entries) => {
    entries.forEach((entry) => positionPill(entry.target));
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

function updatePills() {
    document.querySelectorAll(navSelector).forEach((nav) => {
        if (!observedNavs.has(nav)) {
            observedNavs.add(nav);
            nav.setAttribute('wire:ignore.self', '');
            resizeObserver.observe(nav);
        }

        positionPill(nav);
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
