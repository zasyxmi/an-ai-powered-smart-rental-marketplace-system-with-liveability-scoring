import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mountFinancialCharts } from '../../resources/js/admin-financial-charts.js';

function fixture() {
    const canvases = ['payments', 'fees'].map(key => ({ dataset: { financialChart: key }, parentElement: { hidden: true } }));
    const instances = new Map();
    class FakeChart {
        static getChart(canvas) { return instances.get(canvas); }
        constructor(canvas, options) { this.canvas = canvas; this.options = options; instances.set(canvas, this); }
        destroy() { this.destroyed = true; instances.delete(this.canvas); }
    }
    return { canvases, FakeChart, root: { querySelectorAll: () => canvases } };
}

test('financial charts retain integer sen, fee gaps and accurate currency formatting', () => {
    const { root, FakeChart, canvases } = fixture();
    const charts = mountFinancialCharts(root, { labels: ['28 Nov', '29 Nov'], payments: [10025, 0], fees: [123, null] }, FakeChart);
    assert.equal(charts.length, 2);
    assert.equal(charts[0].options.type, 'bar');
    assert.equal(charts[1].options.type, 'line');
    assert.deepEqual(charts[1].options.data.datasets[0].data, [123, null]);
    assert.equal(charts[1].options.data.datasets[0].spanGaps, false);
    assert.equal(charts[1].options.data.datasets[0].tension, 0);
    assert.match(charts[0].options.options.plugins.tooltip.callbacks.label({ raw: 10025 }), /100\.25/);
    assert.equal(charts[0].options.options.animation, false);
    assert.equal(canvases[0].parentElement.hidden, false);
});

test('remount destroys old instances and missing fee evidence does not leave a stale chart', () => {
    const { root, FakeChart, canvases } = fixture();
    const original = mountFinancialCharts(root, { labels: ['Nov'], payments: [36050], fees: [123] }, FakeChart);
    const next = mountFinancialCharts(root, { labels: ['Nov'], payments: [36050], fees: [null] }, FakeChart);
    assert.ok(original.every(chart => chart.destroyed));
    assert.equal(next.length, 1);
    assert.equal(canvases[1].parentElement.hidden, true);
    assert.deepEqual(mountFinancialCharts(null, null, FakeChart), []);
});

test('a renderer failure leaves exact-value fallback available without showing an empty canvas', () => {
    const { root, canvases } = fixture();
    class BrokenChart {
        static getChart() { return null; }
        constructor() { throw new Error('Synthetic canvas failure'); }
    }
    assert.deepEqual(mountFinancialCharts(root, { labels: ['Nov'], payments: [1], fees: [] }, BrokenChart), []);
    assert.ok(canvases.every(canvas => canvas.parentElement.hidden));
});
