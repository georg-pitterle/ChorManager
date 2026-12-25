import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import vm from 'node:vm';

const require = createRequire(import.meta.url);
const offlineModule = require('../../public/js/offline-store.js');
const { classifyRequest } = offlineModule;
const { purgeForeignData, signalSignOut } = require('../../public/js/offline-session.js');

// Was der Service Worker abfängt - und vor allem, was nicht: Mit Netz soll sich die
// Anwendung verhalten, als gäbe es "Offline üben" gar nicht.

const ORIGIN = 'https://chor.example';
const kind = (url, method = 'GET', mode = 'no-cors') => (
    classifyRequest({ method, mode, url: new URL(url, ORIGIN).href, origin: ORIGIN })
);

test('Anfragen werden nach Pfad, Methode und Art unterschieden', () => {
    const cases = [
        ['/attachments/5/preview', 'GET', 'no-cors', 'attachment'],
        ['/attachments/5/download', 'GET', 'navigate', 'attachment'],
        ['/attachments/5/preview', 'POST', 'cors', 'ignore'],
        ['/finances/attachments/5/preview', 'GET', 'cors', 'ignore'],
        ['/attachments/5/delete', 'GET', 'cors', 'ignore'],
        ['/logout', 'POST', 'navigate', 'ignore'],
        ['/dashboard', 'GET', 'navigate', 'navigation'],
        ['/offline', 'GET', 'navigate', 'offline-page'],
        ['/profile', 'POST', 'navigate', 'ignore'],
        ['/css/style.css?v=1', 'GET', 'no-cors', 'shell'],
        ['/js/downloads.js?v=1', 'GET', 'no-cors', 'shell'],
        ['/vendor/pdfjs/pdf.min.mjs', 'GET', 'cors', 'shell'],
        ['/theme.css', 'GET', 'no-cors', 'shell'],
        ['/icons/icon-192.png', 'GET', 'no-cors', 'shell'],
        ['/manifest.webmanifest', 'GET', 'cors', 'shell'],
        ['/favicon.ico', 'GET', 'no-cors', 'shell'],
        ['/sw.js', 'GET', 'same-origin', 'ignore'],
        ['/notifications/badge', 'GET', 'cors', 'ignore'],
        ['https://anderswo.example/css/style.css', 'GET', 'no-cors', 'ignore'],
    ];
    for (const [url, method, mode, expected] of cases) {
        assert.equal(kind(url, method, mode), expected, method + ' ' + url);
    }
});

// Führt public/sw.js mit nachgebauter Umgebung aus.
function startWorker({ network, saved = {}, clientPath = '/dashboard', cookies }) {
    const listeners = {};
    const calls = { purged: 0 };
    const store = {
        responseFor: async (id) => saved['attachment:' + id] ?? null,
        shellResponse: async (url) => saved[new URL(url, ORIGIN).pathname] ?? null,
        purge: async () => { calls.purged += 1; },
    };
    const self = {
        location: { origin: ORIGIN },
        addEventListener: (name, handler) => { listeners[name] = handler; },
        cookieStore: cookies ? { get: async (name) => (name in cookies ? { value: cookies[name] } : null) } : undefined,
        clients: { get: async () => ({ url: ORIGIN + clientPath }) },
        ChorOffline: { ...offlineModule, openOfflineStore: () => store },
    };
    vm.runInNewContext(readFileSync(new URL('../../public/sw.js', import.meta.url), 'utf8'), {
        self, importScripts() {}, fetch: network, URL, Response, Promise,
    });

    return {
        calls,
        async request(url, { method = 'GET', mode = 'no-cors', clientId = 'c1', resultingClientId = '' } = {}) {
            const event = {
                clientId,
                resultingClientId,
                request: { url: ORIGIN + url, method, mode, headers: new Headers() },
                waitUntil(promise) { event.waiting = promise; },
                respondWith(promise) { event.answer = promise; },
            };
            listeners.fetch(event);
            await event.waiting;
            return event.answer === undefined ? 'nicht abgefangen' : (await event.answer).text();
        },
    };
}

const online = async (request) => new Response('netz ' + new URL(request.url).pathname);
const offline = async () => { throw new TypeError('Failed to fetch'); };
const navigate = { mode: 'navigate' };

test('Seitenaufruf kommt mit Netz vom Server, auch wenn die Offline-Seite da ist', async () => {
    const worker = startWorker({ network: online, saved: { '/offline': new Response('offline-seite') } });
    assert.equal(await worker.request('/dashboard', navigate), 'netz /dashboard');
});

test('Die Offline-Seite selbst kommt vom Gerät, damit sie bei schwachem Netz nicht hängt', async () => {
    const worker = startWorker({ network: online, saved: { '/offline': new Response('offline-seite') } });
    assert.equal(await worker.request('/offline', navigate), 'offline-seite');
    assert.equal(await startWorker({ network: online }).request('/offline', navigate), 'netz /offline');
});

test('Fehlerantwort des Servers bleibt stehen', async () => {
    const worker = startWorker({
        network: async () => new Response('Wartung', { status: 503 }),
        saved: { '/offline': new Response('offline-seite') },
    });
    assert.equal(await worker.request('/dashboard', navigate), 'Wartung');
});

test('Ohne Netz erscheint die Offline-Seite, ohne gespeicherte Seite der Fehler des Browsers', async () => {
    const worker = startWorker({ network: offline, saved: { '/offline': new Response('offline-seite') } });
    assert.equal(await worker.request('/dashboard', navigate), 'offline-seite');
    await assert.rejects(startWorker({ network: offline }).request('/dashboard', navigate), TypeError);
});

test('Gespeicherter Anhang kommt vom Gerät, jeder andere aus dem Netz', async () => {
    const worker = startWorker({ network: online, saved: { 'attachment:5': new Response('gerät') } });
    assert.equal(await worker.request('/attachments/5/preview'), 'gerät');
    assert.equal(await worker.request('/attachments/6/preview'), 'netz /attachments/6/preview');
});

test('Nach einer Abmeldung kommt nichts mehr vom Gerät, auch bevor es geräumt ist', async () => {
    const saved = { 'attachment:5': new Response('gerät') };
    const signedOut = startWorker({ network: online, saved, cookies: { offline_purge: '1' } });
    assert.equal(await signedOut.request('/attachments/5/preview'), 'netz /attachments/5/preview');
    const signedIn = startWorker({ network: online, saved, cookies: {} });
    assert.equal(await signedIn.request('/attachments/5/preview'), 'gerät');
});

test('Styles kommen für die Offline-Seite vom Gerät, für andere Seiten zuerst aus dem Netz', async () => {
    const saved = () => ({ '/css/style.css': new Response('gerät') });
    const offlinePage = startWorker({ network: online, saved: saved(), clientPath: '/offline' });
    assert.equal(await offlinePage.request('/css/style.css'), 'gerät');
    // Ohne Netz trägt die Offline-Seite die Adresse, die eigentlich aufgerufen wurde.
    const elsewhere = startWorker({ network: offline, saved: saved(), clientPath: '/dashboard' });
    assert.equal(await elsewhere.request('/css/style.css'), 'gerät');
    const normalPage = startWorker({ network: online, saved: saved() });
    assert.equal(await normalPage.request('/css/style.css'), 'netz /css/style.css');
});

test('Die Offline-Seite als Ersatz für eine andere wartet bei schwachem Netz nicht auf jede Datei', async () => {
    let connected = false;
    const worker = startWorker({
        network: (request) => (connected ? online(request) : offline()),
        saved: { '/offline': new Response('offline-seite'), '/css/style.css': new Response('gerät') },
    });
    await worker.request('/dashboard', { ...navigate, resultingClientId: 'ersatz' });
    connected = true;
    assert.equal(await worker.request('/js/a.js', { clientId: 'ersatz' }), 'netz /js/a.js');
    assert.equal(await worker.request('/css/style.css', { clientId: 'ersatz' }), 'gerät');
    // Eine gewöhnliche Seite bekommt weiterhin die Fassung des Servers.
    assert.equal(await worker.request('/css/style.css', { clientId: 'c1' }), 'netz /css/style.css');
});

test('Eine Anfrage ohne Seitenkennung gilt nie als Offline-Seite', async () => {
    let connected = false;
    const worker = startWorker({
        network: (request) => (connected ? online(request) : offline()),
        saved: { '/offline': new Response('offline-seite'), '/css/style.css': new Response('gerät') },
    });
    await worker.request('/dashboard', { ...navigate, resultingClientId: '' });
    connected = true;
    assert.equal(await worker.request('/css/style.css', { clientId: '' }), 'netz /css/style.css');
});

test('Eine Abmelde-Anfrage allein löscht nichts', async () => {
    // Auch eine fremde Seite kann ein Formular an /logout schicken. Ob wirklich abgemeldet
    // wurde, weiß nur der Server.
    const worker = startWorker({ network: online });
    assert.equal(await worker.request('/logout', { method: 'POST', mode: 'navigate' }), 'nicht abgefangen');
    assert.equal(worker.calls.purged, 0);
});

function sessionCase({ userId, cookie = '', stored = true }) {
    const done = [];
    const page = {
        cookie,
        get log() { return done; },
    };
    const store = {
        purge: async () => { done.push('alles'); },
        purgeIfForeign: async (id) => { done.push('fremd:' + id); },
    };
    return purgeForeignData({
        userId, page, caches: { has: async () => stored }, openStore: () => store,
    }).then(() => ({ done, cookie: page.cookie }));
}

test('Nach einer vom Server bestätigten Abmeldung wird gelöscht und das Signal verbraucht', async () => {
    const result = await sessionCase({ cookie: 'a=b; offline_purge=1' });
    assert.deepEqual(result.done, ['alles']);
    assert.equal(result.cookie, 'offline_purge=; Max-Age=0; Path=/; SameSite=Lax');

    // Auch wenn dieselbe Person schon wieder angemeldet ist.
    assert.deepEqual((await sessionCase({ userId: '7', cookie: 'offline_purge=1' })).done, ['alles']);
});

test('Ohne Abmeldung zählt nur, wem das Gespeicherte gehört', async () => {
    assert.deepEqual((await sessionCase({ userId: '7' })).done, ['fremd:7']);
    // Abgelaufene Sitzung auf der Anmeldeseite: Das Material bleibt.
    assert.deepEqual((await sessionCase({ userId: undefined })).done, []);
    assert.deepEqual((await sessionCase({ userId: '7', stored: false })).done, []);
});

// Lag die Seite offen, bis die Sitzung ablief, weist der Server das Formular ab, bevor er
// das Signal setzen kann. Wer "Abmelden" gedrückt hat, will trotzdem nichts zurücklassen.
test('Das eigene Abmeldeformular setzt das Signal schon beim Absenden', () => {
    const signalFor = (action) => {
        const page = { cookie: '' };
        signalSignOut({ getAttribute: () => action }, page);
        return page.cookie;
    };
    assert.equal(signalFor('/logout'), 'offline_purge=1; Max-Age=31536000; Path=/; SameSite=Lax');
    assert.equal(signalFor('/oidc/logout'), 'offline_purge=1; Max-Age=31536000; Path=/; SameSite=Lax');
    assert.equal(signalFor('/profile'), '');
    assert.equal(signalFor(null), '');
});
