import test from 'node:test';
import assert from 'node:assert/strict';
import { createMessageStore, createRecovery, mountChat, validMessage } from '../../public/js/chat-messages.js';
import { createReadTracker } from '../../public/js/chat-read.js';
import { mountUnread } from '../../public/js/chat-unread.js';

const context = { threadId: 10, participants: [1, 2] };
const message = (id, overrides = {}) => ({ id, chat_thread_id: 10, sender_id: 2, message: `Message ${id}`,
    message_type: 'text', created_at: '2026-11-29T10:00:00+00:00', ...overrides });

class Element {
    dataset = {};
    children = [];
    listeners = new Map();
    textContent = '';
    className = '';
    value = '';
    disabled = false;
    scrolls = 0;
    addEventListener(name, fn) { const items = this.listeners.get(name) ?? []; items.push(fn); this.listeners.set(name, items); }
    removeEventListener(name, fn) { this.listeners.set(name, (this.listeners.get(name) ?? []).filter((item) => item !== fn)); }
    async emit(name, event = { preventDefault() {} }) { await Promise.all((this.listeners.get(name) ?? []).map((fn) => fn(event))); }
    append(...items) { for (const item of items) { item.parent = this; this.children.push(item); } }
    insertBefore(item, next) { item.parent = this; if (!next) this.children.push(item); else this.children.splice(this.children.indexOf(next), 0, item); }
    remove() { if (this.parent) this.parent.children.splice(this.parent.children.indexOf(this), 1); }
    querySelectorAll(selector) { return this.children.flatMap((child) => [...(selector === '[data-message-id]' && child.dataset.messageId ? [child] : []), ...child.querySelectorAll(selector)]); }
    querySelector(selector) { return this.children.find((child) => (selector.startsWith('.') && child.className.split(' ').includes(selector.slice(1))) || (selector === '[data-read-indicator]' && child.dataset.readIndicator)) ?? this.children.map((child) => child.querySelector(selector)).find(Boolean); }
    focus() { this.focused = true; }
    scrollIntoView() { this.scrolls++; }
}

function fixture(fetcher, older = false) {
    const root = new Element();
    root.dataset = { threadId: '10', tenantId: '1', landlordId: '2', userId: '1', otherName: 'Landlord', canSend: '1',
        syncAfterId: '0', historyUrl: '/tenant/conversations/10', timezone: 'UTC', ...(older ? { olderPage: '1' } : {}) };
    const elements = Object.fromEntries(['history', 'error', 'connection', 'sync', 'activity', 'status', 'form', 'input', 'button'].map((key) => [key, new Element()]));
    const selectorMap = { '[data-chat-history]': elements.history, '[data-chat-error]': elements.error, '[data-chat-connection]': elements.connection,
        '[data-chat-sync]': elements.sync, '[data-chat-activity]': elements.activity, '[data-conversation-status]': elements.status, '[data-chat-message-form]': elements.form };
    root.querySelector = (selector) => selectorMap[selector] ?? null;
    elements.form.action = '/tenant/conversations/10/messages';
    elements.form.querySelector = (selector) => selector === '[name="message"]' ? elements.input : elements.button;
    elements.input.dataset.maxLength = '2000';
    const doc = new Element();
    doc.querySelector = () => ({ content: 'synthetic-csrf' });
    doc.createElement = () => new Element();
    doc.documentElement = { scrollHeight: 2000 };
    doc.visibilityState = 'visible';
    const win = new Element();
    win.location = { href: 'http://localhost/tenant/conversations/10', origin: 'http://localhost' };
    win.innerHeight = 500;
    win.scrollY = 0;
    const api = mountChat(root, { fetcher, doc, win });
    return { root, doc, win, api, ...elements };
}

const response = (data, status = 200) => ({ ok: status >= 200 && status < 300, status, json: async () => data });
const emptyHistory = () => response({ messages: [], next_after_id: 0, until_id: 0, has_more: false, can_send: true, status: 'active' });

test('message store deduplicates HTTP/event/history IDs and preserves chronological order', () => {
    const store = createMessageStore(context);
    assert.equal(store.add(message(3)), true);
    assert.equal(store.add(message(1, { created_at: '2026-11-29T09:00:00+00:00' })), true);
    assert.equal(store.add(message(2)), true);
    assert.equal(store.add(message(3)), false);
    assert.deepEqual(store.ordered().map((item) => item.id), [1, 2, 3]);
});

test('invalid, cross-thread, non-participant and unsafe field types are rejected', () => {
    for (const override of [{ chat_thread_id: 11 }, { sender_id: 999 }, { id: '1' }, { id: -1 }, { message: {} }, { message_type: 'html' }, { created_at: 'bad' }]) {
        assert.equal(validMessage(message(1, override), context), false);
    }
});

test('recovery walks multiple pages without advancing its cursor from an out-of-order event', async () => {
    const store = createMessageStore(context);
    store.add(message(5));
    const calls = [];
    const recovery = createRecovery(2, async (after, until) => {
        calls.push([after, until]);
        return after === 2 ? { messages: [message(3), message(4)], next_after_id: 4, until_id: 5, has_more: true }
            : { messages: [message(5)], next_after_id: 5, until_id: 5, has_more: false };
    }, (item) => store.add(item), () => {});
    await recovery.sync();
    assert.deepEqual(calls, [[2, null], [4, 5]]);
    assert.deepEqual(store.ordered().map((item) => item.id), [3, 4, 5]);
    assert.equal(recovery.after(), 5);
});

test('recovery is bounded and explicitly signals more work rather than skipping messages', async () => {
    let calls = 0;
    const recovery = createRecovery(0, async (after) => ({ messages: [message(++calls)], next_after_id: after + 1, until_id: 20, has_more: true }), () => {}, () => {});
    assert.equal(await recovery.sync(), true);
    assert.equal(calls, 10);
    assert.equal(recovery.after(), 10);
});

test('recovery rejects a non-progressing page', async () => {
    const recovery = createRecovery(2, async () => ({ messages: [], next_after_id: 2, until_id: 4, has_more: true }), () => {}, () => {});
    await assert.rejects(recovery.sync(), /Invalid history/);
});

test('recovery rejects malformed message entries without advancing its watermark', async () => {
    const recovery = createRecovery(2, async () => ({ messages: [null], next_after_id: 3, until_id: 3, has_more: false }), () => {}, () => {});
    await assert.rejects(recovery.sync(), /Invalid history/);
    assert.equal(recovery.after(), 2);
});

test('rendering uses textContent and does not force-scroll someone reading older messages', () => {
    const f = fixture(async () => emptyHistory(), true);
    const html = '<script>alert(1)</script>\n😊';
    assert.equal(f.api.receive(message(1, { message: html })), true);
    assert.equal(f.history.children[0].querySelector('.chat-message-text').textContent, html);
    assert.equal(f.history.children[0].scrolls, 0);
    assert.equal(f.history.children[0].className.includes('justify-content-start'), true);
    f.api.destroy();
});

test('broadcast before POST response produces one bubble and clears only confirmed input', async () => {
    let finish;
    let requests = 0;
    const f = fixture(async (_url, options) => {
        requests++;
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'synthetic-csrf');
        return new Promise((resolve) => { finish = resolve; });
    });
    f.input.value = 'My message';
    const pending = f.form.emit('submit');
    await f.form.emit('submit');
    assert.equal(requests, 1);
    assert.equal(f.button.disabled, true);
    const saved = message(1, { sender_id: 1, message: 'My message' });
    f.api.receive(saved);
    assert.equal(f.input.value, 'My message');
    finish(response({ success: true, message: saved }, 201));
    await pending;
    assert.equal(f.history.children.length, 1);
    assert.equal(f.input.value, '');
    assert.equal(f.button.disabled, false);
    f.api.destroy();
});

test('validation or ambiguous network failure preserves unsent text without retry', async () => {
    for (const fetcher of [async () => response({ errors: { message: ['Too long.'] } }, 422), async () => { throw new TypeError('Network unavailable'); }]) {
        const f = fixture(fetcher);
        f.input.value = 'Unsent text';
        await f.form.emit('submit');
        assert.equal(f.input.value, 'Unsent text');
        assert.equal(f.history.children.length, 0);
        assert.equal(f.button.disabled, false);
        assert.ok(f.error.textContent);
        f.api.destroy();
    }
});

test('closed submission disables composer and preserves draft', async () => {
    const f = fixture(async () => response({ message: 'Closed' }, 409));
    f.input.value = 'Keep my draft';
    await f.form.emit('submit');
    assert.equal(f.input.value, 'Keep my draft');
    assert.equal(f.button.disabled, true);
    assert.equal(f.input.disabled, true);
    f.api.destroy();
});

test('authorization loss locks composer and ignores subsequent private events', async () => {
    const f = fixture(async () => response({ message: 'Forbidden' }, 403));
    f.input.value = 'Keep this draft';
    await f.form.emit('submit');
    assert.equal(f.input.value, 'Keep this draft');
    assert.equal(f.button.disabled, true);
    assert.equal(f.history.hidden, true);
    assert.equal(f.api.receive(message(2)), false);
    assert.equal(f.history.children.length, 0);
    f.api.destroy();
});

test('HTTP response before broadcast also renders a persisted message once', async () => {
    const saved = message(8, { sender_id: 1 });
    const f = fixture(async () => response({ success: true, message: saved }, 201));
    f.input.value = 'Send this';
    await f.form.emit('submit');
    f.api.receive(saved);
    assert.equal(f.history.children.length, 1);
    assert.equal(f.history.children[0].className.includes('justify-content-end'), true);
    f.api.destroy();
});

test('a delayed older event cannot scroll a reader away from the latest message', () => {
    const f = fixture(async () => emptyHistory());
    f.win.scrollY = 2000;
    f.api.receive(message(9));
    f.api.receive(message(2, { created_at: '2026-11-29T09:00:00+00:00' }));
    assert.equal(f.history.children[0].scrolls, 0);
    assert.equal(f.history.children[1].scrolls, 1);
    f.api.destroy();
});

test('cleanup prevents stale POST results from rendering after leaving', async () => {
    let finish;
    const f = fixture(async () => new Promise((resolve) => { finish = resolve; }));
    f.input.value = 'Leaving';
    const pending = f.form.emit('submit');
    f.api.destroy();
    finish(response({ success: true, message: message(1) }, 201));
    await pending;
    assert.equal(f.history.children.length, 0);
    assert.equal(f.input.value, 'Leaving');
    assert.equal(f.root.__smartRentalChat, undefined);
});

test('one private subscription is used and cleaned up, and subscription ack triggers recovery', async () => {
    const f = fixture(async () => emptyHistory());
    const connection = { bind() {}, unbind() { this.unbound = true; } };
    let listened;
    let subscribed;
    const channel = { listen(event, callback) { assert.ok(['.chat.message.sent.v1', '.chat.messages.read.v1'].includes(event)); if (event === '.chat.message.sent.v1') listened = callback; return this; },
        subscribed(callback) { subscribed = callback; return this; }, error() { return this; }, stopListening() { this.stopped = true; } };
    const echo = { connector: { pusher: { connection } }, private(name) { assert.equal(name, 'chat.10'); return channel; },
        leave(name) { this.left = name; }, disconnect() { this.disconnected = true; } };
    let instances = 0;
    const factory = () => { instances++; return echo; };
    f.api.attachRealtime(factory);
    f.api.attachRealtime(factory);
    assert.equal(instances, 1);
    subscribed();
    await new Promise((resolve) => setImmediate(resolve));
    assert.match(f.connection.textContent, /Connected/);
    listened(message(1));
    listened(message(1));
    assert.equal(f.history.children.length, 1);
    f.api.destroy();
    assert.equal(echo.left, 'chat.10');
    assert.equal(echo.disconnected, true);
    assert.equal(connection.unbound, true);
    assert.equal(channel.stopped, true);
});

test('read receipts arriving before a message or twice never revert confirmed read status', () => {
    const f = fixture(async () => emptyHistory());
    const readAt = '2026-11-29T10:01:00+00:00';
    f.api.applyRead({ chat_thread_id: 10, reader_id: 2, messages: [{ id: 20, read_at: readAt }] });
    f.api.receive(message(20, { sender_id: 1 }));
    const indicator = f.history.children[0].querySelector('[data-read-indicator]');
    assert.equal(indicator.textContent, '✓✓ Read');
    f.api.receive(message(20, { sender_id: 1, read_at: null }));
    f.api.applyRead({ chat_thread_id: 999, reader_id: 2, messages: [{ id: 20, read_at: 'bad' }] });
    assert.equal(indicator.textContent, '✓✓ Read');
    assert.equal(f.history.children[0].dataset.readAt, readAt);
    f.api.destroy();
});

test('only incoming intersecting messages on a visible page are acknowledged', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const root = new Element();
    root.dataset = { threadId: '10', userId: '1', tenantId: '1', landlordId: '2', readUrl: '/reads' };
    const doc = new Element();
    doc.visibilityState = 'hidden';
    const win = new Element();
    let update;
    let observed = [];
    win.IntersectionObserver = class {
        constructor(callback) { update = callback; }
        observe(node) { observed.push(node); }
        disconnect() {}
    };
    const incoming = new Element(); incoming.dataset.messageId = '3';
    const own = new Element(); own.dataset.messageId = '4';
    const calls = [];
    const tracker = createReadTracker({ root, doc, win, outgoingIds: () => [], request: async (_url, options) => {
        calls.push(JSON.parse(options.body));
        return { messages: [{ id: 3, read_at: '2026-11-29T10:02:00+00:00' }] };
    }, onRead(data) { incoming.dataset.readAt = data.messages[0].read_at; } });
    tracker.register(message(3), incoming);
    tracker.register(message(4, { sender_id: 1 }), own);
    assert.deepEqual(observed, [incoming]);
    update([{ target: incoming, isIntersecting: true }]);
    t.mock.timers.tick(1000);
    assert.equal(calls.length, 0);
    doc.visibilityState = 'visible';
    await doc.emit('visibilitychange');
    t.mock.timers.tick(201);
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(calls, [{ message_ids: [3] }]);
    tracker.destroy();
});

test('user unread invalidations fetch authoritative counts and duplicate events never decrement locally', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const root = new Element(); root.dataset = { userId: '1', unreadUrl: '/tenant/conversations/unread' };
    root.textContent = '9';
    const doc = new Element(); const win = new Element();
    win.location = { href: 'http://localhost/tenant/dashboard', origin: 'http://localhost' };
    let event;
    let calls = 0;
    const channel = { listen(name, callback) { assert.equal(name, '.chat.unread.changed.v1'); event = callback; return this; }, subscribed() { return this; }, error() { return this; }, stopListening() {} };
    const echo = { private(name) { assert.equal(name, 'chat.user.1'); return channel; }, leave() {}, disconnect() {} };
    const badge = mountUnread(root, { doc, win, fetcher: async () => { calls++; return response({ user_id: 1, total: 3, conversations: [] }); } });
    badge.attachRealtime(() => echo);
    event({ user_id: 2 }); t.mock.timers.tick(300);
    assert.equal(calls, 0);
    for (let index = 0; index < 20; index++) event({ user_id: 1 });
    assert.equal(root.textContent, '9');
    t.mock.timers.tick(201);
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(calls, 1);
    assert.equal(root.textContent, '3');
    assert.equal(root.hidden, false);
    badge.destroy();
});

test('desktop Enter sends while Shift Enter and IME composition keep the draft', async () => {
    const f = fixture(async () => emptyHistory());
    f.win.matchMedia = () => ({ matches: true });
    let submissions = 0;
    f.form.requestSubmit = () => { submissions++; };
    for (const event of [{ key: 'Enter', shiftKey: true }, { key: 'Enter', isComposing: true }, { key: 'Enter', keyCode: 229 }]) {
        await f.input.emit('keydown', { ...event, preventDefault() { throw new Error('Must preserve composed input'); } });
    }
    assert.equal(submissions, 0);
    let prevented = false;
    await f.input.emit('keydown', { key: 'Enter', preventDefault() { prevented = true; } });
    assert.equal(submissions, 1);
    assert.equal(prevented, true);
    f.api.destroy();
    assert.equal(f.input.listeners.get('keydown').length, 0);
});
