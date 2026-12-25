// Service Worker: Installierbarkeit als App, Push-Benachrichtigungen und "Offline üben".
//
// Er legt selbst nichts in den Speicher. Was ohne Netz da ist, hat jemand unter
// "Probenmaterial" bewusst gespeichert (js/offline-store.js); hier wird es nur
// ausgeliefert. Alles andere kommt immer vom Server.
importScripts('/js/push-target.js', '/js/offline-store.js');

const offlineStore = self.ChorOffline.openOfflineStore();

// Seiten, die unter ihrer eigenen Adresse die Offline-Seite bekommen haben. Beendet der
// Browser den Service Worker, geht das verloren; dann gilt wieder: erst das Netz.
const replacedClients = new Set();

self.addEventListener('install', event => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', event => {
    event.waitUntil(self.clients.claim());
});

// Seitenaufruf: immer der Server, auch dessen Fehlerseiten. Nur wenn gar keine Antwort
// kommt, erscheint die gespeicherte Offline-Seite - ohne sie der Fehler des Browsers.
async function answerNavigation(request, resultingClientId) {
    try {
        return await fetch(request);
    } catch (error) {
        const page = await offlineStore.shellResponse('/offline').catch(() => null);
        if (page) {
            if (resultingClientId) {
                replacedClients.add(resultingClientId);
            }
            return page;
        }
        throw error;
    }
}

// Wer die Offline-Seite selbst aufruft, bekommt sie sofort - auch bei schwachem Netz, das
// zwar da ist, aber nicht antwortet.
async function answerOfflinePage(request) {
    return (await offlineStore.shellResponse('/offline').catch(() => null)) || fetch(request);
}

// Abgemeldet, aber noch nicht geräumt (js/offline-session.js) - etwa nach der Abmeldung über
// eine andere Anwendung. Ältere Browser kennen cookieStore nicht; dort räumt die nächste Seite.
async function isSignedOut() {
    try {
        const signal = self.cookieStore ? await self.cookieStore.get('offline_purge') : null;
        return Boolean(signal);
    } catch (error) {
        return false;
    }
}

// Gespeichertes zuerst vom Gerät, auch mit Netz: Der Inhalt eines Anhangs ändert sich
// nie, und bei schwachem Empfang im Probenraum ist das der Unterschied.
async function answerAttachment(request) {
    if (await isSignedOut()) {
        return fetch(request);
    }
    const [, id, action] = self.ChorOffline.ATTACHMENT_PATH.exec(new URL(request.url).pathname);
    const saved = await offlineStore.responseFor(Number(id), action, request.headers.get('Range')).catch(() => null);

    return saved || fetch(request);
}

// Styles und Skripte: Die Offline-Seite nimmt ihre gespeicherte Fassung, jede andere
// Seite die des Servers.
async function answerShell(request, clientId) {
    const client = clientId ? await self.clients.get(clientId) : null;
    const forOfflinePage = replacedClients.has(clientId)
        || (Boolean(client) && new URL(client.url).pathname === '/offline');
    const saved = () => offlineStore.shellResponse(request.url).catch(() => null);

    if (forOfflinePage) {
        return (await saved()) || fetch(request);
    }
    try {
        return await fetch(request);
    } catch (error) {
        const response = await saved();
        if (response) {
            return response;
        }
        throw error;
    }
}

self.addEventListener('fetch', event => {
    if (!offlineStore) {
        return;
    }

    const request = event.request;
    const kind = self.ChorOffline.classifyRequest({
        method: request.method,
        mode: request.mode,
        url: request.url,
        origin: self.location.origin,
    });

    if (kind === 'attachment') {
        event.respondWith(answerAttachment(request));
    } else if (kind === 'navigation') {
        event.respondWith(answerNavigation(request, event.resultingClientId));
    } else if (kind === 'offline-page') {
        event.respondWith(answerOfflinePage(request));
    } else if (kind === 'shell') {
        event.respondWith(answerShell(request, event.clientId));
    }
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
