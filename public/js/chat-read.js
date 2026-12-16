export const READ_EVENT = '.chat.messages.read.v1';

export function readTimestamp(value) {
    return typeof value === 'string' && /(Z|[+-]\d\d:\d\d)$/.test(value) && Number.isFinite(Date.parse(value));
}

// ID acknowledgements are batched only while their incoming bubbles are actually visible.
export function createReadTracker({ root, doc, win, request, onRead, outgoingIds }) {
    const entries = new Map();
    let timer = null;
    let stopped = false;
    let running = false;
    let stateOffset = 0;
    const viewport = root.querySelector?.('[data-chat-scroll]');
    const observer = root.dataset.readUrl && win.IntersectionObserver ? new win.IntersectionObserver((updates) => {
        for (const update of updates) {
            const entry = entries.get(Number(update.target.dataset.messageId));
            if (entry) entry.visible = update.isIntersecting;
        }
        schedule();
    }, { threshold: 0.1 }) : null;
    const isVisible = (entry) => {
        if (doc.visibilityState !== 'visible' || entry.node.dataset.readAt) return false;
        if (observer) return entry.visible;
        const box = entry.node.getBoundingClientRect?.();
        const clip = viewport?.getBoundingClientRect?.();
        return box && box.bottom > Math.max(0, clip?.top ?? 0) && box.top < Math.min(win.innerHeight, clip?.bottom ?? win.innerHeight);
    };
    async function flush() {
        timer = null;
        if (stopped || running || !root.dataset.readUrl || doc.visibilityState !== 'visible') return;
        const ids = [...entries].filter(([, entry]) => isVisible(entry)).map(([id]) => id).slice(0, 100);
        if (!ids.length) return;
        running = true;
        try {
            const data = await request(root.dataset.readUrl, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ message_ids: ids }) });
            if (!stopped) {
                onRead({ chat_thread_id: Number(root.dataset.threadId), reader_id: Number(root.dataset.userId), messages: data.messages });
                doc.dispatchEvent?.(new Event('chat-unread-refresh'));
            }
        } catch { /* Idempotent acknowledgement can be retried on visibility/reconnect; never claim a read on failure. */ }
        finally {
            running = false;
            if (!stopped && ids.every((id) => entries.get(id)?.node.dataset.readAt)) schedule();
        }
    }
    function schedule() {
        if (!timer && !stopped && root.dataset.readUrl && doc.visibilityState === 'visible') timer = setTimeout(flush, 200);
    }
    const api = {
        register(message, node) {
            if (message.sender_id !== Number(root.dataset.userId) && !message.read_at) entries.set(message.id, { node, visible: false });
            if (entries.has(message.id)) observer?.observe(node);
            schedule();
        },
        schedule,
        async reconcile() {
            if (!root.dataset.readUrl || stopped) return false;
            const ids = outgoingIds();
            let pages = 0;
            while (stateOffset < ids.length && pages++ < 10 && !stopped) {
                const chunk = ids.slice(stateOffset, stateOffset + 100);
                const url = new URL(root.dataset.readUrl, win.location.href);
                chunk.forEach((id) => url.searchParams.append('message_ids[]', String(id)));
                const data = await request(url);
                if (!stopped) onRead({ chat_thread_id: Number(root.dataset.threadId), reader_id: Number(root.dataset.userId) === Number(root.dataset.tenantId) ? Number(root.dataset.landlordId) : Number(root.dataset.tenantId), messages: data.messages });
                stateOffset += chunk.length;
            }
            const more = stateOffset < ids.length;
            if (!more) stateOffset = 0;
            schedule();
            return more;
        },
        destroy() {
            stopped = true;
            clearTimeout(timer);
            observer?.disconnect();
            doc.removeEventListener('visibilitychange', schedule);
            win.removeEventListener('scroll', schedule);
            win.removeEventListener('resize', schedule);
            viewport?.removeEventListener('scroll', schedule);
            entries.clear();
        },
    };
    doc.addEventListener('visibilitychange', schedule);
    win.addEventListener('scroll', schedule, { passive: true });
    win.addEventListener('resize', schedule);
    viewport?.addEventListener('scroll', schedule, { passive: true });
    return api;
}
