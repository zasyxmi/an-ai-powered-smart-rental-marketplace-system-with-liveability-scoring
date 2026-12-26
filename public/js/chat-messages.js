import { createReadTracker, readTimestamp, READ_EVENT } from './chat-read.js';

export const CHAT_EVENT = '.chat.message.sent.v1';

export function validMessage(message, context) {
    return message !== null && typeof message === 'object' && Number.isSafeInteger(message.id) && message.id > 0
        && message.chat_thread_id === context.threadId && context.participants.includes(message.sender_id)
        && typeof message.message === 'string' && message.message.trim().length > 0 && message.message.length <= 65535 && message.message_type === 'text'
        && (message.read_at == null || readTimestamp(message.read_at))
        && typeof message.created_at === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(message.created_at)
        && /(Z|[+-]\d{2}:\d{2})$/.test(message.created_at) && Number.isFinite(Date.parse(message.created_at));
}

export function compareMessages(a, b) {
    return Date.parse(a.created_at) - Date.parse(b.created_at) || a.id - b.id;
}

export function createMessageStore(context) {
    const records = new Map();
    return {
        add(message) {
            if (!validMessage(message, context) || records.has(message.id)) return false;
            records.set(message.id, message);
            return true;
        },
        ordered: () => [...records.values()].sort(compareMessages),
    };
}

// The cursor advances only through authorized history, never through an out-of-order event or POST.
export function createRecovery(afterId, loadPage, receive, applyState) {
    let after = afterId;
    let until = null;
    let running = null;
    let stopped = false;
    let pending = false;
    async function run() {
        let hasMore = false;
        for (let page = 0; page < 10 && !stopped; page++) {
            const data = await loadPage(after, until);
            if (stopped) return false;
            if (!data || !Array.isArray(data.messages) || data.messages.length > 30 || typeof data.has_more !== 'boolean'
                || !Number.isSafeInteger(data.next_after_id) || data.next_after_id < after
                || !Number.isSafeInteger(data.until_id) || data.until_id < data.next_after_id
                || (until !== null && data.until_id !== until)
                || (data.has_more && data.next_after_id <= after)
                || data.messages.some((m) => m === null || typeof m !== 'object' || !Number.isSafeInteger(m.id) || m.id <= after || m.id > data.next_after_id)) {
                throw new Error('Invalid history response. Refresh latest messages.');
            }
            for (const message of data.messages) receive(message);
            applyState(data);
            after = data.next_after_id;
            until = data.until_id;
            hasMore = data.has_more;
            if (!hasMore) { until = null; break; }
        }
        return hasMore;
    }
    return {
        sync() {
            if (stopped) return Promise.resolve(false);
            if (running) { pending = true; return running; }
            running = run().then(async (more) => {
                if (pending && !more && !stopped) {
                    pending = false;
                    const again = await run();
                    return again || pending;
                }
                return more;
            }).finally(() => { running = null; pending = false; });
            return running;
        },
        stop() { stopped = true; },
        after: () => after,
    };
}

export function mountChat(root, { fetcher = globalThis.fetch?.bind(globalThis), doc = globalThis.document, win = globalThis.window } = {}) {
    if (root.__smartRentalChat) return root.__smartRentalChat;
    const context = { threadId: Number(root.dataset.threadId), participants: [Number(root.dataset.tenantId), Number(root.dataset.landlordId)] };
    const store = createMessageStore(context);
    const list = root.querySelector('[data-chat-history]');
    const nodes = new Map();
    for (const item of list.querySelectorAll('[data-message-id]')) {
        const value = { id: Number(item.dataset.messageId), chat_thread_id: context.threadId, sender_id: Number(item.dataset.senderId),
            message: item.querySelector('.chat-message-text').textContent, message_type: 'text', created_at: item.dataset.createdAt, read_at: item.dataset.readAt || null };
        if (store.add(value)) nodes.set(value.id, item);
    }
    const form = root.querySelector('[data-chat-message-form]');
    const input = form?.querySelector('[name="message"]');
    const button = form?.querySelector('[data-chat-send]');
    const error = root.querySelector('[data-chat-error]');
    const syncError = root.querySelector('[data-chat-sync-error]') ?? error;
    const connectionLabel = root.querySelector('[data-chat-connection]');
    const syncButton = root.querySelector('[data-chat-sync]');
    const csrf = doc.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const controllers = new Set();
    let alive = true;
    let accessAllowed = true;
    let submitting = false;
    let canSend = root.dataset.canSend === '1';
    let echo = null;
    let channel = null;
    let stateConnection = null;
    let hasConnected = false;
    let activity = Number(root.dataset.activityTime || 0);
    let readTracker;
    const pendingReceipts = new Map();
    const channelName = `chat.${context.threadId}`;
    const formatTime = (value) => new Intl.DateTimeFormat('en-GB', { timeZone: root.dataset.timezone || 'UTC',
        dateStyle: 'medium', timeStyle: 'short', hour12: false }).format(new Date(value));
    const showError = (text) => { if (alive) error.textContent = text; };
    const setConnection = (text) => { if (alive) connectionLabel.textContent = text; };
    const updateComposer = () => { if (button) button.disabled = submitting || !canSend; if (input) input.disabled = !canSend; };
    function denyAccess() {
        accessAllowed = false;
        canSend = false;
        updateComposer();
        syncButton.disabled = true;
        list.hidden = true;
        readTracker?.destroy();
        for (const controller of controllers) controller.abort();
        channel?.stopListening(CHAT_EVENT);
        echo?.leave(channelName);
        echo?.disconnect();
        setConnection('Conversation unavailable. Refresh or sign in again.');
    }
    function applyRead(data) {
        if (!alive || !accessAllowed || data?.chat_thread_id !== context.threadId || !context.participants.includes(data.reader_id)
            || !Array.isArray(data.messages) || data.messages.length > 100) return;
        for (const state of data.messages) {
            if (!Number.isSafeInteger(state?.id) || state.id < 1 || !readTimestamp(state.read_at)) continue;
            const node = nodes.get(state.id);
            if (!node) { pendingReceipts.set(state.id, { reader: data.reader_id, read_at: state.read_at }); continue; }
            if (Number(node.dataset.senderId) === data.reader_id || node.dataset.readAt) continue;
            node.dataset.readAt = state.read_at;
            const indicator = node.querySelector('[data-read-indicator]');
            if (indicator) {
                indicator.textContent = '✓✓ Read';
                indicator.className = 'small d-block text-info';
                indicator.dataset.readAt = state.read_at;
                indicator.setAttribute?.('aria-label', 'Read');
                indicator.setAttribute?.('title', `Read ${formatTime(state.read_at)}`);
            }
        }
    }
    function applyState(data) {
        if (!accessAllowed) return;
        if (typeof data.can_send !== 'boolean' || typeof data.status !== 'string') throw new Error('Invalid conversation state. Refresh this page.');
        canSend = data.can_send;
        const status = root.querySelector('[data-conversation-status]');
        status.textContent = data.status === 'closed' ? 'Closed — read only' : (canSend ? 'Open' : 'Unavailable for new messages');
        if (!canSend) showError('This conversation is closed or unavailable for new messages. History remains readable.');
        updateComposer();
    }
    function receive(message, forceScroll = false) {
        if (!alive || !accessAllowed || !validMessage(message, context)) return false;
        const viewport = root.querySelector('[data-chat-scroll]');
        const nearBottom = !root.dataset.olderPage && (viewport ? viewport.scrollHeight - viewport.scrollTop - viewport.clientHeight < 180 : win.innerHeight + win.scrollY >= doc.documentElement.scrollHeight - 180);
        if (!store.add(message)) {
            if (readTimestamp(message.read_at)) applyRead({ chat_thread_id: context.threadId, reader_id: context.participants.find((id) => id !== message.sender_id), messages: [{ id: message.id, read_at: message.read_at }] });
            return false;
        }
        root.querySelector('[data-chat-empty]')?.remove();
        const item = doc.createElement('li');
        const outgoing = message.sender_id === Number(root.dataset.userId);
        item.className = `d-flex mb-3 ${outgoing ? 'justify-content-end' : 'justify-content-start'}`;
        item.id = `message-${message.id}`;
        item.dataset.messageId = String(message.id);
        item.dataset.senderId = String(message.sender_id);
        item.dataset.createdAt = message.created_at;
        item.dataset.readAt = message.read_at || '';
        const bubble = doc.createElement('article');
        bubble.className = `chat-bubble ${outgoing ? 'chat-bubble--outgoing' : 'chat-bubble--incoming'}`;
        const name = doc.createElement('p');
        name.className = 'small fw-semibold mb-1';
        name.textContent = outgoing ? 'You' : root.dataset.otherName;
        const text = doc.createElement('div');
        text.className = 'chat-message-text';
        text.textContent = message.message;
        const time = doc.createElement('time');
        time.className = 'small d-block mt-2';
        time.dateTime = message.created_at;
        time.textContent = formatTime(message.created_at);
        bubble.append(name, text, time);
        if (outgoing) {
            const indicator = doc.createElement('span');
            indicator.className = `small d-block ${message.read_at ? 'text-info' : ''}`;
            indicator.dataset.readIndicator = '1';
            indicator.textContent = message.read_at ? '✓✓ Read' : '✓ Sent';
            indicator.setAttribute?.('aria-label', message.read_at ? 'Read' : 'Sent');
            bubble.append(indicator);
        }
        item.append(bubble);
        nodes.set(message.id, item);
        const ordered = store.ordered();
        const next = ordered[ordered.findIndex((m) => m.id === message.id) + 1];
        list.insertBefore(item, next ? nodes.get(next.id) : null);
        decorateDates();
        readTracker?.register(message, item);
        const pendingRead = pendingReceipts.get(message.id);
        if (pendingRead) {
            applyRead({ chat_thread_id: context.threadId, reader_id: pendingRead.reader, messages: [{ id: message.id, read_at: pendingRead.read_at }] });
            pendingReceipts.delete(message.id);
        }
        if (Date.parse(message.created_at) >= activity) {
            activity = Date.parse(message.created_at);
            root.querySelector('[data-chat-activity]').textContent = formatTime(message.created_at);
        }
        if (!next && ((forceScroll && !root.dataset.olderPage) || nearBottom)) {
            if (viewport) viewport.scrollTop = viewport.scrollHeight;
            else item.scrollIntoView?.({ block: 'nearest', behavior: 'smooth' });
        } else if (!next) {
            const jump = root.querySelector('[data-chat-jump]');
            if (jump) jump.hidden = false;
        }
        return true;
    }
    async function request(url, options = {}) {
        if (!accessAllowed) throw new Error('Conversation access is unavailable. Refresh or sign in again.');
        const target = new URL(url, win.location.href);
        if (target.origin !== win.location.origin) throw new Error('Chat must use the current website session.');
        const controller = new AbortController();
        controllers.add(controller);
        const timeout = setTimeout(() => controller.abort(), 30000);
        try {
            const response = await fetcher(target.href, { ...options, credentials: 'same-origin', signal: controller.signal,
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, ...(options.headers ?? {}) } });
            const data = await response.json().catch(() => null);
            if (!response.ok) {
                if ([401, 403, 404].includes(response.status) && alive) denyAccess();
                if (response.status === 409 && alive) applyState({ status: 'closed', can_send: false });
                const text = response.status === 422 ? Object.values(data?.errors ?? {}).flat().join(' ')
                    : ({ 401: 'Your session expired. Sign in again.', 403: 'Conversation access is unavailable.', 404: 'Conversation access is unavailable.',
                        409: 'This conversation is closed or unavailable for new messages.', 419: 'Your session expired. Refresh before sending.',
                        429: 'Too many requests. Please wait before trying again.' }[response.status]);
                const failure = new Error(text || 'We could not confirm the result. Refresh messages before trying again.');
                failure.httpStatus = response.status;
                throw failure;
            }
            return data;
        } finally { clearTimeout(timeout); controllers.delete(controller); }
    }
    const recovery = createRecovery(Number(root.dataset.syncAfterId), async (after, until) => {
        const url = new URL(root.dataset.historyUrl, win.location.href);
        url.searchParams.set('after_id', String(after));
        if (until !== null) url.searchParams.set('until_id', String(until));
        return request(url);
    }, (message) => {
        if (!validMessage(message, context)) throw new Error('Invalid history data. Refresh latest messages.');
        receive(message);
    }, applyState);
    let autoSyncTimer;
    async function sync() {
        if (!alive || !accessAllowed || syncButton.disabled) return;
        syncButton.disabled = true;
        syncError.textContent = '';
        try {
            const more = await recovery.sync();
            const moreReadStates = await readTracker?.reconcile();
            if (alive) syncButton.textContent = more || moreReadStates ? 'Continue recovering messages' : 'Sync messages';
        } catch (failure) { if (alive) syncError.textContent = failure.name === 'AbortError' ? 'History refresh timed out. Use Sync messages or refresh.' : failure.message; }
        finally { if (alive) syncButton.disabled = !accessAllowed; }
    }
    async function submit(event) {
        event.preventDefault();
        if (submitting || !canSend || !alive || !accessAllowed) return;
        const value = input.value;
        if (!value.trim() || [...value].length > Number(input.dataset.maxLength)) { showError('Enter a message within the character limit.'); input.focus(); return; }
        submitting = true;
        updateComposer();
        button.textContent = 'Sending…';
        showError('');
        try {
            const data = await request(form.action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ message: value }) });
            if (!alive || !accessAllowed) return;
            if (data?.success !== true || !validMessage(data.message, context)) throw new Error('We could not confirm the result. Refresh messages before trying again.');
            receive(data.message, true);
            if (input.value === value) input.value = '';
        } catch (failure) { showError([401,403,404,409,419,422,429].includes(failure.httpStatus) ? `Failed: ${failure.message}`
            : `Status uncertain: ${failure.name === 'AbortError' ? 'Sending timed out. Check messages before retrying; your message may have been saved.' : failure.message}`); }
        finally { submitting = false; if (alive) { button.textContent = 'Send message'; updateComposer(); } }
    }
    const onVisibility = () => { if (doc.visibilityState === 'visible') sync(); };
    function onState({ current }) {
        if (!accessAllowed) return;
        if (current === 'connected') { setConnection('Connecting…'); }
        else if (current === 'connecting') setConnection(hasConnected ? 'Reconnecting…' : 'Connecting…');
        else setConnection('Live updates unavailable');
    }
    const api = {
        receive, sync, applyRead,
        startAutoSync() {
            if (autoSyncTimer || !alive || !accessAllowed) return;
            setConnection('Automatic updates');
            autoSyncTimer = win.setInterval(() => {
                if (!accessAllowed) win.clearInterval(autoSyncTimer);
                else if (doc.visibilityState === 'visible') sync();
            }, 2000);
            sync();
        },
        unavailable: () => setConnection('Live updates unavailable'),
        attachRealtime(createEcho) {
            if (echo || !alive || !accessAllowed) return;
            try {
                setConnection('Connecting…');
                echo = createEcho();
                stateConnection = echo.connector.pusher.connection;
                stateConnection.bind('state_change', onState);
                channel = echo.private(channelName);
                channel.listen(CHAT_EVENT, (message) => receive(message)).listen(READ_EVENT, applyRead).subscribed(() => {
                    if (!alive || !accessAllowed) return;
                    hasConnected = true;
                    setConnection('Connected');
                    sync();
                }).error((failure) => {
                    if ([401, 403, 404].includes(Number(failure?.status))) { denyAccess(); return; }
                    setConnection('Unable to connect to live chat. Refresh or sign in again.');
                });
            } catch {
                stateConnection?.unbind('state_change', onState);
                echo?.leave(channelName);
                echo?.disconnect();
                echo = null;
                api.unavailable();
            }
        },
        destroy() {
            if (!alive) return;
            alive = false;
            win.clearInterval(autoSyncTimer);
            recovery.stop();
            readTracker?.destroy();
            input?.removeEventListener('input', resizeInput); input?.removeEventListener('keydown', inputKey); jump?.removeEventListener('click', jumpLatest);
            for (const controller of controllers) controller.abort();
            stateConnection?.unbind('state_change', onState);
            channel?.stopListening(CHAT_EVENT);
            channel?.stopListening(READ_EVENT);
            echo?.leave(channelName);
            echo?.disconnect();
            form?.removeEventListener('submit', submit);
            syncButton.removeEventListener('click', sync);
            doc.removeEventListener('visibilitychange', onVisibility);
            win.removeEventListener('pagehide', api.destroy);
            delete root.__smartRentalChat;
        },
    };
    root.__smartRentalChat = api;
    function decorateDates() {
        let previous;
        for (const message of store.ordered()) {
            const node = nodes.get(message.id);
            if (!node?.querySelector || !node.prepend) continue;
            const day = new Intl.DateTimeFormat('en-GB', { timeZone: root.dataset.timezone || 'UTC', dateStyle: 'medium' }).format(new Date(message.created_at));
            node.querySelector('[data-chat-date]')?.remove();
            if (day !== previous) {
                const label = doc.createElement('div');
                label.dataset.chatDate = '1'; label.className = 'chat-date'; label.textContent = day;
                node.prepend(label);
            }
            previous = day;
        }
    }
    const viewport = root.querySelector('[data-chat-scroll]');
    const jump = root.querySelector('[data-chat-jump]');
    const jumpLatest = () => { if (viewport) viewport.scrollTop = viewport.scrollHeight; if (jump) jump.hidden = true; };
    jump?.addEventListener('click', jumpLatest);
    const resizeInput = () => { if (input?.style) { input.style.height = 'auto'; input.style.height = `${Math.min(160, input.scrollHeight)}px`; } };
    const inputKey = (event) => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && event.keyCode !== 229 && win.matchMedia?.('(pointer: fine)').matches) {
            event.preventDefault(); form?.requestSubmit();
        }
    };
    input?.addEventListener('input', resizeInput);
    input?.addEventListener('keydown', inputKey);
    decorateDates();
    if (!root.dataset.olderPage) jumpLatest();
    readTracker = createReadTracker({ root, doc, win, request, onRead: applyRead,
        outgoingIds: () => store.ordered().filter((message) => message.sender_id === Number(root.dataset.userId)).map((message) => message.id) });
    for (const message of store.ordered()) readTracker.register(message, nodes.get(message.id));
    form?.addEventListener('submit', submit);
    syncButton.addEventListener('click', sync);
    doc.addEventListener('visibilitychange', onVisibility);
    win.addEventListener('pagehide', api.destroy);
    updateComposer();
    return api;
}

if (typeof document !== 'undefined') {
    const start = () => { const root = document.querySelector('[data-chat-root]'); if (root) mountChat(root); };
    start();
    window.addEventListener('pageshow', start);
}

