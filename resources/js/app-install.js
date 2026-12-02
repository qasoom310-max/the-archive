/*
 * The ERP as an installed app (Chrome / Edge on Mac and Windows):
 *  - registers the background helper (public/sw.js),
 *  - shows "Install the app" buttons ([data-install-app]) when the browser offers it,
 *  - keeps the number on the app icon in step with the bell ([data-unread-count]),
 *  - window.erpPush: turn pop-up notifications on/off for this computer.
 */
const swSupported = 'serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost' || location.hostname === '127.0.0.1');

if (swSupported) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
    });
}

// ── Install button ──
let installPrompt = null;
const isInstalled = () => window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;

function refreshInstallButtons() {
    document.querySelectorAll('[data-install-app]').forEach((el) => {
        el.hidden = !(installPrompt && !isInstalled());
    });
}

window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    installPrompt = event;
    refreshInstallButtons();
});
window.addEventListener('appinstalled', () => { installPrompt = null; refreshInstallButtons(); });

window.erpInstall = async () => {
    if (!installPrompt) return;
    installPrompt.prompt();
    try { await installPrompt.userChoice; } catch (e) {}
    installPrompt = null;
    refreshInstallButtons();
};

// ── Counter on the app icon (same number as the bell) ──
function syncBadge() {
    if (!('setAppBadge' in navigator)) return;
    const el = document.querySelector('[data-unread-count]');
    if (!el) return;
    const n = parseInt(el.getAttribute('data-unread-count') || '0', 10) || 0;
    (n > 0 ? navigator.setAppBadge(n) : navigator.clearAppBadge()).catch(() => {});
}

document.addEventListener('DOMContentLoaded', () => { refreshInstallButtons(); syncBadge(); });
document.addEventListener('livewire:navigated', () => { refreshInstallButtons(); syncBadge(); });
// The bell re-renders on its own poll; re-read its number after every Livewire update.
const hookLivewire = () => window.Livewire.hook('commit', ({ succeed }) => succeed(() => queueMicrotask(syncBadge)));
if (window.Livewire) { hookLivewire(); } else { document.addEventListener('livewire:init', hookLivewire, { once: true }); }

// ── Pop-up notifications on this computer ──
function keyToBytes(base64) {
    const padded = (base64 + '='.repeat((4 - (base64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(padded);
    return Uint8Array.from(raw, (c) => c.charCodeAt(0));
}

function csrf() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
}

async function post(url, body) {
    const res = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: JSON.stringify(body),
    });
    if (!res.ok) throw new Error('HTTP ' + res.status);
    return res;
}

window.erpPush = {
    supported() {
        return swSupported && 'PushManager' in window && 'Notification' in window;
    },
    /** 'unsupported' | 'blocked' | 'on' | 'off' */
    async state() {
        if (!this.supported()) return 'unsupported';
        if (Notification.permission === 'denied') return 'blocked';
        const reg = await navigator.serviceWorker.getRegistration('/');
        const sub = reg ? await reg.pushManager.getSubscription() : null;
        return sub && Notification.permission === 'granted' ? 'on' : 'off';
    },
    async enable() {
        if (!this.supported()) return 'unsupported';
        const permission = await Notification.requestPermission();
        if (permission !== 'granted') return permission === 'denied' ? 'blocked' : 'off';
        const reg = await navigator.serviceWorker.register('/sw.js', { scope: '/' }).then(() => navigator.serviceWorker.ready);
        const { key } = await (await fetch('/push/key', { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json();
        let sub = await reg.pushManager.getSubscription();
        if (!sub) {
            sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyToBytes(key) });
        }
        await post('/push/subscribe', sub.toJSON());
        return 'on';
    },
    async disable() {
        if (!this.supported()) return 'unsupported';
        const reg = await navigator.serviceWorker.getRegistration('/');
        const sub = reg ? await reg.pushManager.getSubscription() : null;
        if (sub) {
            try { await post('/push/unsubscribe', { endpoint: sub.endpoint }); } catch (e) {}
            await sub.unsubscribe();
        }
        return 'off';
    },
};
