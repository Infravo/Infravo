const charts = new Map();
let renderer;
let scheduled = false;
let navigating = false;

async function synchronize() {
    scheduled = false;
    if (navigating) return;

    for (const [root, chart] of charts) {
        if (!root.isConnected) {
            chart.destroy();
            charts.delete(root);
        }
    }

    const roots = document.querySelectorAll('[data-ops-chart]');
    if (!roots.length) return;

    try {
        renderer ??= import('./echarts-renderer');
        const { mountChart } = await renderer;
        if (navigating) return;

        for (const root of roots) {
            if (!root.isConnected) continue;
            if (!charts.has(root)) charts.set(root, mountChart(root));
            charts.get(root).sync();
        }
    } catch {
        renderer = null;
        for (const root of roots) {
            const message = root.querySelector('[data-chart-error]');
            if (message) message.hidden = false;
        }
    }
}

function schedule() {
    if (scheduled || navigating) return;
    scheduled = true;
    requestAnimationFrame(synchronize);
}

function start() {
    new MutationObserver((mutations) => {
        if (mutations.some(({ target }) => !target.parentElement?.closest('[data-chart-canvas]') && !target.closest?.('[data-chart-canvas]'))) schedule();
    }).observe(document.body, { childList: true, subtree: true, characterData: true });

    new MutationObserver(schedule).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    schedule();
}

document.addEventListener('livewire:navigating', () => {
    navigating = true;
    for (const chart of charts.values()) chart.destroy();
    charts.clear();
});
document.addEventListener('livewire:navigated', () => {
    navigating = false;
    schedule();
});

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
else start();
