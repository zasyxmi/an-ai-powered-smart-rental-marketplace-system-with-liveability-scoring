export function mountUnread(root, { doc = document, win = window, fetcher = fetch.bind(globalThis) } = {}) {
    if (root.__chatUnread) return root.__chatUnread;
    let alive = true;
    let running = false;
    let pending = false;
    let timer = null;
    let echo;
    let channel;
    const abort = new AbortController();
    async function refresh() {
        if (!alive) return;
        if (running) { pending = true; return; }
        running = true;
        try {
            const url = new URL(root.dataset.unreadUrl, win.location.href);
            if (url.origin !== win.location.origin) return;
            for (const badge of doc.querySelectorAll('[data-chat-thread-unread]')) url.searchParams.append('thread_ids[]', badge.dataset.chatThreadUnread);
            const response = await fetcher(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: abort.signal });
            if (!response.ok) return;
            const data = await response.json();
            if (alive && data.user_id !== Number(root.dataset.userId)) { root.hidden = true; api.destroy(); return; }
            if (!alive || !Number.isSafeInteger(data.total) || data.total < 0 || !Array.isArray(data.conversations)) return;
            root.textContent = String(data.total);
            root.hidden = data.total === 0;
            for (const label of doc.querySelectorAll('[data-chat-total-copy]')) label.textContent = `${data.total} unread`;
            for (const count of data.conversations) {
                if (!Number.isSafeInteger(count.id) || !Number.isSafeInteger(count.unread_count) || count.unread_count < 0) continue;
                for (const preview of doc.querySelectorAll('[data-chat-preview]')) {
                    if (Number(preview.dataset.chatPreview) === count.id && typeof count.preview === 'string') preview.textContent = count.preview;
                }
                for (const time of doc.querySelectorAll('[data-chat-sidebar-time]')) {
                    if (Number(time.dataset.chatSidebarTime) === count.id && typeof count.activity_label === 'string') time.textContent = count.activity_label;
                }
                for (const badge of doc.querySelectorAll('[data-chat-thread-unread]')) {
                    if (Number(badge.dataset.chatThreadUnread) === count.id) { badge.textContent = String(count.unread_count); badge.hidden = count.unread_count === 0; }
                }
            }
        } catch { /* Keep the last authoritative count when offline. */ }
        finally { running = false; if (pending && alive) { pending = false; schedule(); } }
    }
    function schedule() { if (alive && !timer) timer = setTimeout(() => { timer = null; refresh(); }, 200); }
    const visible = () => { if (doc.visibilityState === 'visible') schedule(); };
    const name = `chat.user.${root.dataset.userId}`;
    let autoSyncTimer;
    const api = {
        refresh,
        startAutoSync() {
            if (autoSyncTimer || !alive) return;
            autoSyncTimer = win.setInterval(visible, 10000);
            refresh();
        },
        attachRealtime(createEcho) {
            if (echo || !alive) return;
            echo = createEcho();
            channel = echo.private(name).listen('.chat.unread.changed.v1', (event) => {
                if (event?.user_id === Number(root.dataset.userId)) schedule();
            }).subscribed(refresh).error(() => {});
        },
        destroy() {
            alive = false;
            win.clearInterval(autoSyncTimer);
            abort.abort();
            clearTimeout(timer);
            channel?.stopListening('.chat.unread.changed.v1');
            echo?.leave(name);
            echo?.disconnect();
            doc.removeEventListener('visibilitychange', visible);
            doc.removeEventListener('chat-unread-refresh', schedule);
            win.removeEventListener('pagehide', api.destroy);
            delete root.__chatUnread;
        },
    };
    root.__chatUnread = api;
    doc.addEventListener('visibilitychange', visible);
    doc.addEventListener('chat-unread-refresh', schedule);
    win.addEventListener('pagehide', api.destroy);
    return api;
}
