import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { mountChat } from '../../public/js/chat-messages.js';
import { mountUnread } from '../../public/js/chat-unread.js';

let sharedEcho;
window.addEventListener('pagehide', () => { sharedEcho = null; });

function startChatRealtime() {
    const root = document.querySelector('[data-chat-root]');
    const badge = document.querySelector('[data-chat-total-unread]');
    if (!root && !badge) return;
    const chat = root ? mountChat(root) : null;
    const unread = badge ? mountUnread(badge) : null;
    const key = import.meta.env.VITE_REVERB_APP_KEY;
    const host = import.meta.env.VITE_REVERB_HOST;
    const scheme = import.meta.env.VITE_REVERB_SCHEME || 'http';
    const port = Number(import.meta.env.VITE_REVERB_PORT || (scheme === 'https' ? 443 : 8080));
    if (!key || !host || !['http', 'https'].includes(scheme) || !Number.isInteger(port) || port < 1 || port > 65535
        || (location.protocol === 'https:' && scheme !== 'https')) {
        chat?.startAutoSync();
        unread?.startAutoSync();
        return;
    }
    const connect = () => sharedEcho ??= new Echo({ broadcaster: 'reverb', Pusher, key, wsHost: host, wsPort: port, wssPort: port,
        forceTLS: scheme === 'https', enabledTransports: ['ws', 'wss'], enableStats: false, cluster: 'mt1',
        authEndpoint: '/broadcasting/auth', csrfToken: document.querySelector('meta[name="csrf-token"]')?.content,
        auth: { headers: { Accept: 'application/json' } },
    });
    chat?.attachRealtime(connect);
    unread?.attachRealtime(connect);
}

startChatRealtime();
window.addEventListener('pageshow', startChatRealtime);
