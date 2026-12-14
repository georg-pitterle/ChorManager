// Service Worker: Installierbarkeit als App und Push-Benachrichtigungen.
// Kein Caching - die Anwendung braucht den Server ohnehin.
importScripts('/js/push-target.js');

self.addEventListener('install', event => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', event => {
    event.waitUntil(self.clients.claim());
});

// Inhalt kommt vom Server (PushQueueService): title, body, url, tag. Derselbe tag
// ersetzt eine ältere Nachricht zum selben Anlass, statt sich daneben zu stapeln.
self.addEventListener('push', event => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = {};
    }

    const title = typeof data.title === 'string' && data.title !== '' ? data.title : 'ChorManager';
    event.waitUntil(self.registration.showNotification(title, {
        body: typeof data.body === 'string' ? data.body : '',
        icon: '/icons/icon-192.png',
        badge: '/icons/icon-192.png',
        tag: typeof data.tag === 'string' && data.tag !== '' ? data.tag : undefined,
        data: { url: data.url },
    }));
});

// Klick: ein offenes ChorManager-Fenster nach vorn holen und dorthin führen,
// sonst ein neues öffnen.
self.addEventListener('notificationclick', event => {
    event.notification.close();
    const target = self.resolvePushTarget(
        event.notification.data && event.notification.data.url,
        self.location.origin
    );

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windows) {
            if (new URL(client.url).origin === self.location.origin && 'focus' in client) {
                await client.focus();
                if ('navigate' in client) {
                    await client.navigate(target);
                }
                return;
            }
        }
        await self.clients.openWindow(target);
    })());
});
