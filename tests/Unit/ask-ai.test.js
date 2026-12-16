import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

function setup() {
    class Element {
        constructor() { this.children = []; this.events = {}; this.style = {}; this.value = ''; this.textContent = ''; }
        append(el) { this.children.push(el); }
        replaceChildren() { this.children = []; }
        addEventListener(name, fn) { this.events[name] = fn; }
        focus() {}
        set innerHTML(value) { throw new Error('Unsafe HTML rendering'); }
    }
    const selectors = ['messages', 'question', 'send', 'loading', 'clear', 'error', 'form'];
    const elements = Object.fromEntries(selectors.map(name => [`[data-${name}]`, new Element()]));
    const suggestion = new Element(); suggestion.textContent = 'rent for two pax';
    const pending = [];
    const root = { dataset: { url: '/properties/10/ask-ai' }, querySelector: key => elements[key], querySelectorAll: () => [suggestion] };
    runInNewContext(readFileSync(new URL('../../public/js/ask-ai.js', import.meta.url), 'utf8'), {
        document: { querySelector: key => key === '[data-ask-ai]' ? root : { content: 'fake-csrf' }, createElement: () => new Element() },
        window: { addEventListener() {} }, URL, AbortController,
        fetch: (url, options) => new Promise(resolve => pending.push({ url, options, resolve })),
    });
    return {
        elements, suggestion, pending,
        send: question => { elements['[data-question]'].value = question; return elements['[data-form]'].events.submit({ preventDefault() {} }); },
        clear: () => elements['[data-clear]'].events.click(),
        messages: () => elements['[data-messages]'].children,
    };
}

test('page load and suggested questions make no requests; duplicate submissions are blocked', async () => {
    const ui = setup();
    ui.suggestion.events.click(); assert.equal(ui.pending.length, 0);
    const first = ui.send('rent'); await ui.send('rent again');
    assert.equal(ui.pending.length, 1);
    assert.equal(ui.pending[0].options.headers['X-CSRF-TOKEN'], 'fake-csrf');
    assert.deepEqual(JSON.parse(ui.pending[0].options.body), { question: 'rent' });
    ui.pending[0].resolve({ ok: true, json: async () => ({ message: 'answer' }) }); await first;
    assert.equal(ui.elements['[data-send]'].disabled, false);
});

test('clearing a chat cancels its request and discards a late response', async () => {
    const ui = setup(); const first = ui.send('rent'); ui.clear();
    assert.equal(ui.pending[0].options.signal.aborted, true);
    ui.pending[0].resolve({ ok: true, json: async () => ({ marketplace_answer: 'stale answer' }) }); await first;
    assert.equal(ui.messages().length, 0);
});

test('untrusted output is rendered literally and unsafe source URLs never become links', async () => {
    const ui = setup(); const pending = ui.send('<script>bad()</script>');
    ui.pending[0].resolve({ ok: true, json: async () => ({ marketplace_answer: '<img src=x onerror=bad()>', google_grounding: [{ category: 'healthcare', summary: '<script>bad()</script>', sources: [{ index: 0, place_url: 'javascript:bad()', attribution: { title: 'Google Maps', url: 'https://maps.google.com/' } }] }] }) });
    await pending;
    const flatten = nodes => nodes.flatMap(node => [node, ...flatten(node.children)]);
    const nodes = flatten(ui.messages());
    assert.ok(nodes.some(node => node.textContent === '<img src=x onerror=bad()>'));
    assert.ok(nodes.some(node => node.textContent === '<script>bad()</script>'));
    assert.ok(!nodes.some(node => node.href?.startsWith('javascript:')));
});

test('rate limit errors are displayed without automatic retries', async () => {
    const ui = setup(); const pending = ui.send('rent');
    ui.pending[0].resolve({ ok: false, status: 429 }); await pending;
    assert.match(ui.elements['[data-error]'].textContent, /Too many/);
    assert.equal(ui.pending.length, 1);
    assert.equal(ui.elements['[data-send]'].disabled, false);
});

test('server conversation IDs accompany follow-ups and New Chat sends a reset', async () => {
    const ui = setup();
    const first = ui.send('rent two pax');
    ui.pending[0].resolve({ ok: true, json: async () => ({ conversation_id: 'server-id', message: 'answer' }) }); await first;
    const second = ui.send('what about three people');
    assert.equal(JSON.parse(ui.pending[1].options.body).conversation_id, 'server-id');
    ui.pending[1].resolve({ ok: true, json: async () => ({ conversation_id: 'server-id', message: 'answer' }) }); await second;
    const reset = ui.clear();
    assert.deepEqual(JSON.parse(ui.pending[2].options.body), { conversation_id: 'server-id' });
    ui.pending[2].resolve({ ok: true }); await reset;
    assert.equal(ui.messages().length, 0);
});
