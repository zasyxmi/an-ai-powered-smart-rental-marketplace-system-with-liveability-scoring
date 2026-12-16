import { test } from 'node:test';
import assert from 'node:assert/strict';
import { initializeNearbyExplorer } from '../../public/js/property-nearby.js';

class Element {
    constructor() { this.listeners = {}; this.checked = false; this.disabled = false; this.textContent = ''; this.innerHTML = ''; }
    addEventListener(name, callback) { this.listeners[name] = callback; }
    setAttribute(name, value) { this[name] = value; }
    fire(name) { return this.listeners[name]?.({ preventDefault() {} }); }
}

function setup(request, includeTransport = false) {
    const checks = ['restaurants', 'safety'].map(value => Object.assign(new Element(), { value }));
    if (includeTransport) checks.push(Object.assign(new Element(), { value: 'transportation' }));
    const estimate = new Element();
    const expand = new Element(), collapse = new Element(), clearResults = new Element();
    const submit = new Element(), all = new Element(), clear = new Element(), status = new Element(), results = new Element();
    const fields = { 'button[type="submit"]': submit, '[data-select-all]': all, '[data-clear-selection]': clear, 'input[name="_token"]': { value: 'csrf' } };
    const form = Object.assign(new Element(), { action: '/properties/1/nearby-facilities', querySelectorAll: () => checks, querySelector: selector => fields[selector] });
    const root = Object.assign(new Element(), { dataset: { transportSearchCount: '5' }, querySelector: selector => ({ '[data-expand-results]': expand, '[data-collapse-results]': collapse, '[data-clear-results]': clearResults, '[data-nearby-search]': form, '[data-search-status]': status, '[data-search-results]': results, '[data-request-estimate]': estimate })[selector] });
    initializeNearbyExplorer(root, request);
    return { expand, collapse, clearResults, checks, estimate, submit, all, clear, status, results, form };
}

test('initialization and accordion interactions make no requests; selection controls only change choices', async () => {
    let calls = 0;
    const ui = setup(() => { calls++; });
    assert.equal(ui.submit.disabled, true);
    ui.all.fire('click');
    assert.equal(ui.submit.disabled, false);
    assert.ok(ui.checks.every(check => check.checked));
    ui.clear.fire('click');
    assert.ok(ui.checks.every(check => !check.checked));
    await ui.form.fire('submit');
    ui.results.fire('show.bs.collapse');
    ui.results.fire('hide.bs.collapse');
    assert.equal(calls, 0);
});

test('submits only selected categories and blocks a concurrent double click', async () => {
    const calls = [];
    let resolve;
    const ui = setup((url, options) => { calls.push({ url, options }); return new Promise(done => { resolve = done; }); });
    ui.checks[0].checked = true;
    const pending = ui.form.fire('submit');
    await ui.form.fire('submit');
    assert.equal(calls.length, 1);
    assert.deepEqual(JSON.parse(calls[0].options.body), { categories: ['restaurants'] });
    assert.equal(calls[0].options.headers['X-CSRF-TOKEN'], 'csrf');
    assert.equal(ui.submit.disabled, true);
    assert.equal(ui.all.disabled, true);
    resolve({ ok: true, json: async () => ({ html: '<div>Results</div>' }) });
    await pending;
    assert.equal(ui.results.innerHTML, '<div>Results</div>');
    assert.equal(ui.submit.disabled, false);
    ui.results.fire('show.bs.collapse');
    assert.equal(calls.length, 1);
});

test('quota and network errors restore controls and show safe status text', async () => {
    const ui = setup(async () => ({ ok: false, status: 429, json: async () => ({}) }));
    ui.all.fire('click');
    await ui.form.fire('submit');
    assert.match(ui.status.textContent, /limit reached/);
    assert.equal(ui.submit.disabled, false);
    const offline = setup(async () => { throw new Error('network'); });
    offline.all.fire('click');
    await offline.form.fire('submit');
    assert.match(offline.status.textContent, /Unable to search/);
    assert.equal(offline.submit.disabled, false);
});

test('partial failure renders returned category messages without additional requests', async () => {
    let calls = 0;
    const ui = setup(async () => { calls++; return { ok: false, status: 502, json: async () => ({ html: '<div>Category failed</div>' }) }; });
    ui.all.fire('click');
    await ui.form.fire('submit');
    assert.match(ui.results.innerHTML, /Category failed/);
    assert.match(ui.status.textContent, /errors/);
    ui.results.fire('show.bs.collapse');
    assert.equal(calls, 1);
});

test('Transportation alone enables detection and estimates all five shared searches', async () => {
    const calls = [];
    const ui = setup(async (url, options) => { calls.push(JSON.parse(options.body)); return { ok: true, json: async () => ({ html: '' }) }; }, true);
    assert.match(ui.estimate.textContent, /searches: 0/);
    ui.checks[2].checked = true;
    ui.checks[2].fire('change');
    assert.equal(ui.submit.disabled, false);
    assert.match(ui.estimate.textContent, /searches: 5/);
    assert.equal(calls.length, 0);
    await ui.form.fire('submit');
    assert.deepEqual(calls[0], { categories: ['transportation'] });
    ui.checks[0].checked = true;
    ui.checks[0].fire('change');
    assert.match(ui.estimate.textContent, /searches: 6/);
    ui.all.fire('click');
    assert.match(ui.estimate.textContent, /searches: 7/);
    ui.clear.fire('click');
    assert.ok(ui.checks.every(check => !check.checked));
    assert.match(ui.estimate.textContent, /searches: 0/);
    assert.equal(calls.length, 1);
});

test('bulk result controls include nested panels and clear without API calls', () => {
    let calls = 0;
    const ui = setup(() => { calls++; });
    const panels = [{}, {}, {}];
    ui.results.querySelectorAll = () => panels;
    const shown = [], hidden = [];
    globalThis.bootstrap = { Collapse: { getOrCreateInstance: panel => ({ show: () => shown.push(panel), hide: () => hidden.push(panel) }) } };
    try {
        ui.expand.fire('click');
        ui.collapse.fire('click');
        assert.deepEqual(shown, panels);
        assert.deepEqual(hidden, panels);
        ui.results.innerHTML = 'Results';
        ui.clearResults.fire('click');
        assert.equal(ui.results.innerHTML, '');
        assert.match(ui.status.textContent, /Results cleared/);
        assert.equal(calls, 0);
    } finally { delete globalThis.bootstrap; }
});
