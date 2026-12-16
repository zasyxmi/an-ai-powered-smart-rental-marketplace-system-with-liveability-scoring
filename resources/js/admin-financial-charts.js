import Chart from 'chart.js/auto';

export function mountFinancialCharts(root, data, ChartType = Chart) {
    const charts = [];
    if (!root || !data || !Array.isArray(data.labels)) return charts;
    for (const canvas of root.querySelectorAll('[data-financial-chart]')) {
        const key = canvas.dataset.financialChart;
        const values = data[key];
        ChartType.getChart(canvas)?.destroy();
        canvas.parentElement.hidden = true;
        if (!Array.isArray(values) || values.length !== data.labels.length || !values.some(value => value !== null && Number.isFinite(value))) continue;
        const format = value => new Intl.NumberFormat('en-MY', { style: 'currency', currency: 'MYR' }).format(value / 100);
        canvas.parentElement.hidden = false;
        try {
            const chart = new ChartType(canvas, {
                type: key === 'payments' ? 'bar' : 'line',
                data: { labels: data.labels, datasets: [{ label: key === 'payments' ? 'Verified payment volume' : 'Recorded service fees', data: values,
                    backgroundColor: key === 'payments' ? '#4ecdc4' : '#1a535c', borderColor: '#1a535c', borderWidth: 2, tension: 0, spanGaps: false, pointRadius: 2 }] },
                options: { responsive: true, maintainAspectRatio: false, animation: false,
                    plugins: { legend: { display: false }, tooltip: { callbacks: { label: context => format(context.raw) } } },
                    scales: { y: { beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6, callback: value => format(value) }, grid: { color: '#cde7df' } }, x: { grid: { display: false }, ticks: { autoSkip: true, maxTicksLimit: 8, maxRotation: 0 } } } },
            });
            charts.push(chart);
        } catch {
            canvas.parentElement.hidden = true;
        }
    }
    return charts;
}

const root = typeof document === 'undefined' ? null : document.querySelector('[data-admin-financial-charts]');
const source = typeof document === 'undefined' ? null : document.getElementById('admin-financial-data');
let active = [];
if (root && source) {
    const mount = () => {
        try {
            active = mountFinancialCharts(root, JSON.parse(source.textContent));
        } catch {
            // The exact-value table remains available.
        }
    };
    mount();
    window.addEventListener('pagehide', () => { active.forEach(chart => chart.destroy()); active = []; });
    window.addEventListener('pageshow', event => { if (event.persisted) mount(); });
}

const analytics = typeof document === 'undefined' ? null : document.getElementById('admin-analytics-data');
if (analytics) {
    const datasets = JSON.parse(analytics.textContent);
    const charts = [];
    const mount = () => {
        for (const canvas of document.querySelectorAll('[data-analytics-chart]')) {
            const series = datasets[canvas.dataset.analyticsChart];
            if (!series?.values.some(value => value !== null && Number(value) !== 0)) continue;
            canvas.parentElement.hidden = false;
            const format = value => new Intl.NumberFormat('en-MY', series.currency ? { style: 'currency', currency: 'MYR' } : {}).format(value);
            try {
                charts.push(new Chart(canvas, {
                    type: series.line ? 'line' : 'bar',
                    data: { labels: series.keys, datasets: [{
                        label: series.label, data: series.values, borderColor: '#1a535c', backgroundColor: '#4ecdc4', tension: 0, spanGaps: false,
                    }] },
                    options: { responsive: true, maintainAspectRatio: false, animation: false,
                        plugins: { legend: { display: false }, tooltip: { callbacks: { label: context => format(context.raw) } } },
                        scales: { y: { beginAtZero: true, ticks: { maxTicksLimit: 6, callback: format } }, x: { ticks: { maxTicksLimit: 9, maxRotation: 0 } } },
                    },
                }));
            } catch {
                canvas.parentElement.hidden = true;
            }
        }
    };
    mount();
    window.addEventListener('pagehide', () => { charts.splice(0).forEach(chart => chart.destroy()); });
    window.addEventListener('pageshow', event => { if (event.persisted) mount(); });
}
