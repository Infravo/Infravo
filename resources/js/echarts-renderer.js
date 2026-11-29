import * as echarts from 'echarts/core';
import { LineChart, BarChart, PieChart } from 'echarts/charts';
import { GridComponent, TooltipComponent, AriaComponent } from 'echarts/components';
import { SVGRenderer } from 'echarts/renderers';

echarts.use([LineChart, BarChart, PieChart, GridComponent, TooltipComponent, AriaComponent, SVGRenderer]);

const resolvedColors = new Map();
let colorContext;

function resolveColor(value) {
    if (resolvedColors.has(value)) return resolvedColors.get(value);
    if (!colorContext) {
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 1;
        colorContext = canvas.getContext('2d', { willReadFrequently: true });
    }
    if (!colorContext) return value;
    colorContext.clearRect(0, 0, 1, 1);
    colorContext.fillStyle = value;
    colorContext.fillRect(0, 0, 1, 1);
    const [red, green, blue, alpha] = colorContext.getImageData(0, 0, 1, 1).data;
    const color = `rgba(${red}, ${green}, ${blue}, ${alpha / 255})`;
    resolvedColors.set(value, color);
    return color;
}

export function mountChart(root) {
    const canvas = root.querySelector('[data-chart-canvas]');
    const description = canvas.getAttribute('aria-label');
    let chart;
    let payload;
    let previousPayload;
    let previousTheme;
    const mode = root.dataset.chartMode ?? 'cumulative';
    const seriesLabel = root.dataset.chartSeries ?? (mode === 'monthly' ? 'Monthly' : 'Cumulative');
    const countLabel = root.dataset.chartCountLabel ?? ':count devices';
    const locale = document.documentElement.lang || 'en';
    const money = new Intl.NumberFormat(locale, { style: 'currency', currency: 'EUR' });
    const compactMoney = new Intl.NumberFormat(locale, { style: 'currency', currency: 'EUR', notation: 'compact', maximumFractionDigits: 0 });
    let destroyed = false;
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');

    function render() {
        if (destroyed || !payload || !canvas.clientWidth || !canvas.clientHeight) return;
        const styles = getComputedStyle(root);
        const color = (name) => resolveColor(styles.getPropertyValue(`--ops-${name}`).trim());
        const muted = color('muted');
        const surface = color('surface');
        const reducedMotion = motion.matches;
        chart ??= echarts.init(canvas, null, { renderer: 'svg' });
        const common = {
            animation: !reducedMotion,
            animationDuration: 500,
            animationDurationUpdate: 300,
            textStyle: { fontFamily: styles.fontFamily },
            aria: { enabled: true, label: { description } },
            tooltip: {
                renderMode: 'richText',
                confine: true,
                backgroundColor: surface,
                borderColor: color('border'),
                padding: [10, 14],
                textStyle: { color: color('text'), fontSize: 12 },
            },
        };

        if (payload.type === 'inventory') {
            chart.setOption({
                ...common,
                tooltip: { ...common.tooltip, trigger: 'item', formatter: (item) => `${item.name}: ${countLabel.replace(':count', item.value)} (${item.percent} %)` },
                series: [{
                    type: 'pie', radius: ['62%', '88%'], center: ['50%', '50%'],
                    avoidLabelOverlap: true,
                    label: { show: false }, labelLine: { show: false },
                    itemStyle: { borderWidth: 3, borderColor: surface, borderRadius: 5 },
                    emphasis: { scale: !reducedMotion, scaleSize: 3 },
                    data: payload.slices.filter((slice) => slice.value > 0).map((slice) => ({ name: slice.name, value: slice.value, itemStyle: { color: color(slice.color) } })),
                }],
            }, { notMerge: true });
        } else {
            const values = mode === 'monthly' ? payload.monthly : payload.cumulative;
            chart.setOption({
                ...common,
                grid: { left: 4, right: 12, top: 24, bottom: 8, containLabel: true },
                tooltip: { ...common.tooltip, trigger: 'axis', axisPointer: { type: 'line', lineStyle: { color: color('blue'), type: 'dashed', opacity: .35 } },
                    formatter: (items) => {
                        const item = items.find((entry) => entry.value !== null && entry.value !== undefined);
                        return item ? `${item.axisValue}\n${seriesLabel}: ${money.format(item.value / 100)}` : '';
                    },
                },
                xAxis: {
                    type: 'category', data: payload.months, boundaryGap: mode === 'monthly',
                    axisLine: { show: false }, axisTick: { show: false },
                    axisLabel: { color: muted, fontSize: 12, margin: 14, hideOverlap: true },
                    axisPointer: { snap: true },
                },
                yAxis: {
                    type: 'value', min: 0, splitNumber: 4,
                    axisLabel: { color: muted, fontSize: 12, margin: 12, formatter: (value) => compactMoney.format(value / 100) },
                    splitLine: { lineStyle: { color: color('border'), type: 'dashed', opacity: .7 } },
                },
                series: [{
                    name: seriesLabel,
                    type: mode === 'monthly' ? 'bar' : 'line',
                    data: values, connectNulls: false, smooth: .25,
                    showSymbol: false, symbol: 'circle', symbolSize: 7,
                    barMaxWidth: 24,
                    itemStyle: { color: color('blue'), borderRadius: [5, 5, 0, 0] },
                    lineStyle: { width: 2.5, color: color('blue'), cap: 'round' },
                    areaStyle: { color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [{ offset: 0, color: color('blue') }, { offset: 1, color: echarts.color.modifyAlpha(color('blue'), 0) }]), opacity: .18 },
                    emphasis: { focus: 'series' },
                }],
            }, { notMerge: true });
        }
        chart.resize();
    }

    function sync() {
        const serialized = root.querySelector('[data-chart-payload]')?.textContent;
        const theme = document.documentElement.classList.contains('dark');
        if (serialized === previousPayload && theme === previousTheme && chart) return;
        try {
            payload = JSON.parse(serialized);
            previousPayload = serialized;
            previousTheme = theme;
            render();
            root.querySelector('[data-chart-error]').hidden = true;
        } catch {
            root.querySelector('[data-chart-error]').hidden = false;
        }
    }

    const resize = new ResizeObserver(() => {
        render();
    });
    resize.observe(canvas);
    motion.addEventListener('change', render);

    return {
        sync,
        destroy() {
            destroyed = true;
            resize.disconnect();
            motion.removeEventListener('change', render);
            chart?.dispose();
        },
    };
}
