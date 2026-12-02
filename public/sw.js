/*
 * Wanaan ERP — the installed app's background helper.
 *
 * Deliberately does NOT intercept page loads (no fetch handler): every page and
 * every Livewire request goes straight to the server exactly as in a browser tab,
 * so nothing can be served stale. It only shows pop-up notifications sent by the
 * server and keeps the counter on the app icon.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let data = {};
    try { data = event.data ? event.data.json() : {}; } catch (e) { data = { title: event.data ? event.data.text() : '' }; }

    const title = data.title || 'Wanaan ERP';
    const tasks = [
        self.registration.showNotification(title, {
            body: data.body || '',
            icon: '/app/icon-192.png',
            badge: '/app/icon-192.png',
            tag: data.tag || undefined,
            renotify: Boolean(data.tag),
            data: { url: data.url || '/' },
        }),
    ];

    if (typeof data.count === 'number' && 'setAppBadge' in self.navigator) {
        tasks.push(data.count > 0 ? self.navigator.setAppBadge(data.count) : self.navigator.clearAppBadge());
    }

    event.waitUntil(Promise.all(tasks).catch(() => {}));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL((event.notification.data && event.notification.data.url) || '/', self.location.origin);
    // Only ever open our own site.
    const url = target.origin === self.location.origin ? target.href : self.location.origin + '/';

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windows) {
            if (new URL(client.url).origin === self.location.origin) {
                await client.focus();
                if ('navigate' in client) { try { await client.navigate(url); } catch (e) {} }
                return;
            }
        }
        await self.clients.openWindow(url);
    })());
});
