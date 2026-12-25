import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { createOfflineStore, parseRange, sizesByKind } = require('../../public/js/offline-store.js');

// Der Gerätespeicher von "Offline üben". Die wichtigste Regel: Ein Projekt gilt erst als
// vorhanden, wenn jede seiner Dateien da ist - sonst steht man im Probenraum ohne Netz
// vor stummen Abspielern.

const ORIGIN = 'https://chor.example';

function fakeCaches() {
    const stores = new Map();
    const keyOf = (request) => {
        const url = new URL(typeof request === 'string' ? request : request.url, ORIGIN);
        return url.pathname + url.search;
    };
    const caches = {
        stores,
        failPut: null,
        async has(name) { return stores.has(name); },
        async keys() { return [...stores.keys()]; },
        async delete(name) { return stores.delete(name); },
        async open(name) {
            if (!stores.has(name)) {
                stores.set(name, new Map());
            }
            const entries = stores.get(name);
            return {
                async match(request) { return entries.get(keyOf(request))?.clone(); },
                async put(request, response) {
                    if (caches.failPut && caches.failPut(name, keyOf(request))) {
                        throw new DOMException('voll', 'QuotaExceededError');
                    }
                    entries.set(keyOf(request), response);
                },
                async delete(request) { return entries.delete(keyOf(request)); },
                async keys() { return [...entries.keys()].map((key) => ({ url: ORIGIN + key })); },
            };
        },
    };
    return caches;
}

const file = (id, size = 4, extra = {}) => ({
    id, label: 'Datei ' + id, name: 'datei-' + id + '.mp3', mime: 'audio/mpeg', size, previewable: true, ...extra,
});
const song = (id, groups) => ({ id, title: 'Lied ' + id, credits: '', groups });
const group = (kind, files) => ({ kind, label: kind, files });
const project = (id, songs) => ({ id, name: 'Projekt ' + id, songs });
const manifestOf = (projects, extra = {}) => ({
    user_id: 7, projects, shell: { version: 'v1', urls: ['/offline', '/js/a.js?v=1'] }, ...extra,
});

function setup({ respond, estimate } = {}) {
    const caches = fakeCaches();
    const fetched = [];
    const fetch = async (url, options = {}) => {
        fetched.push(url);
        if (options.signal?.aborted) {
            throw new DOMException('abgebrochen', 'AbortError');
        }
        const own = respond ? await respond(url, fetched.length) : undefined;
        return own ?? new Response(url.startsWith('/attachments/') ? 'abcd' : 'shell ' + url);
    };
    const storage = estimate ? { estimate: async () => estimate } : undefined;
    const store = createOfflineStore({ caches, fetch, storage });
    const attachments = () => fetched.filter((url) => url.startsWith('/attachments/'));
    return { caches, fetched, attachments, store };
}

const redirected = () => {
    const response = new Response('abcd');
    Object.defineProperty(response, 'redirected', { value: true });
    return response;
};
const rejectsWith = (promise, code) => assert.rejects(promise, (error) => {
    assert.equal(error.code, code);
    return true;
});
const threeFiles = () => manifestOf([project(1, [song(1, [group('audio', [file(1), file(2), file(3)])])])]);
const save = (store, manifest, projectId = 1, extra = {}) => store.saveProject({
    manifest, projectId, kinds: ['sheet', 'audio', 'midi'], ...extra,
});

test('Range-Kopfzeile wird zum Ausschnitt', () => {
    assert.deepEqual(parseRange('bytes=0-1', 10), { start: 0, end: 1 });
    assert.deepEqual(parseRange('bytes=5-', 10), { start: 5, end: 9 });
    assert.deepEqual(parseRange('bytes=5-99', 10), { start: 5, end: 9 });
    assert.deepEqual(parseRange('bytes=-3', 10), { start: 7, end: 9 });
    assert.deepEqual(parseRange('bytes=-30', 10), { start: 0, end: 9 });
    assert.equal(parseRange('bytes=10-', 10), 'unsatisfiable');
    assert.equal(parseRange('bytes=-0', 10), 'unsatisfiable');
    for (const nonsense of ['', null, 'bytes=', 'bytes=-', 'bytes=4-2', 'items=0-1', 'bytes=0-1,3-4']) {
        assert.equal(parseRange(nonsense, 10), null, String(nonsense));
    }
});

test('Größen je Dateiart zählen eine Datei in zwei Liedern nur einmal', () => {
    const shared = file(1, 100);
    assert.deepEqual(
        sizesByKind(project(1, [
            song(1, [group('audio', [shared, file(2, 20)]), group('sheet', [file(3, 5)])]),
            song(2, [group('audio', [shared])]),
        ])),
        { audio: 120, sheet: 5 }
    );
});

test('Gespeicherte Datei kommt ganz, als Ausschnitt oder mit 416', async () => {
    const { store } = setup();
    await save(store, threeFiles());

    const full = await store.responseFor(1, 'preview', null);
    assert.equal(full.status, 200);
    assert.equal(full.headers.get('Content-Type'), 'audio/mpeg');
    assert.equal(full.headers.get('Accept-Ranges'), 'bytes');
    assert.equal(await full.text(), 'abcd');

    const part = await store.responseFor(1, 'preview', 'bytes=1-2');
    assert.equal(part.status, 206);
    assert.equal(part.headers.get('Content-Range'), 'bytes 1-2/4');
    assert.equal(part.headers.get('Content-Length'), '2');
    assert.equal(await part.text(), 'bc');

    const beyond = await store.responseFor(1, 'preview', 'bytes=9-');
    assert.equal(beyond.status, 416);
    assert.equal(beyond.headers.get('Content-Range'), 'bytes */4');

    assert.equal(await store.responseFor(99, 'preview', null), null);
});

test('Nicht darstellbarer Typ kommt immer als Download', async () => {
    const html = file(1, 4, { name: 'böse.html', mime: 'text/html', previewable: false });
    const { store, attachments } = setup();
    await save(store, manifestOf([project(1, [song(1, [group('other', [html])])])]), 1, { kinds: ['other'] });
    assert.deepEqual(attachments(), ['/attachments/1/download']);

    for (const action of ['preview', 'download']) {
        const response = await store.responseFor(1, action, null);
        assert.equal(response.headers.get('Content-Disposition'), "attachment; filename*=UTF-8''b%C3%B6se.html");
        assert.equal(response.headers.get('X-Content-Type-Options'), 'nosniff');
    }
});

test('Projekt ist erst nach der letzten Datei vollständig', async () => {
    const seen = [];
    const { store } = setup({
        respond: async (url) => {
            if (url.startsWith('/attachments/')) {
                seen.push((await store.projectState(1)).status);
            }
        },
    });
    const progress = [];
    assert.equal((await store.projectState(1)).status, 'none');
    await save(store, threeFiles(), 1, { onProgress: (step) => progress.push(step.done + '/' + step.total) });

    assert.deepEqual(seen, ['partial', 'partial', 'partial']);
    assert.deepEqual(progress, ['0/3', '1/3', '2/3', '3/3']);
    const state = await store.projectState(1);
    assert.equal(state.status, 'complete');
    assert.equal(state.bytes, 12);
});

test('Nur gewählte Dateiarten werden geladen', async () => {
    const { store, attachments } = setup();
    const manifest = manifestOf([project(1, [song(1, [group('sheet', [file(1)]), group('audio', [file(2)])])])]);
    await save(store, manifest, 1, { kinds: ['sheet'] });

    assert.deepEqual(attachments(), ['/attachments/1/preview']);
    assert.deepEqual((await store.projectState(1)).kinds, ['sheet']);
});

test('Abbruch lässt das Projekt unvollständig, Fortsetzen lädt nur den Rest', async () => {
    const { store, attachments } = setup();
    const controller = new AbortController();
    const onProgress = ({ done }) => {
        if (done === 2) {
            controller.abort();
        }
    };
    await rejectsWith(save(store, threeFiles(), 1, { onProgress, signal: controller.signal }), 'aborted');
    assert.equal((await store.projectState(1)).status, 'partial');

    const before = attachments().length;
    await save(store, threeFiles());
    assert.deepEqual(attachments().slice(before), ['/attachments/3/preview']);
    assert.equal((await store.projectState(1)).status, 'complete');
});

test('Umleitung auf die Anmeldung wird nicht gespeichert', async () => {
    for (const answer of [redirected, () => new Response('abcd', { status: 401 })]) {
        const { store } = setup({ respond: (url) => (url === '/attachments/2/preview' ? answer() : undefined) });
        await rejectsWith(save(store, threeFiles()), 'session');
        assert.equal(await store.responseFor(2, 'preview', null), null);
        assert.equal((await store.projectState(1)).status, 'partial');
    }
});

test('Eine unbrauchbare Datei hält die übrigen nicht auf und wird beim Namen genannt', async () => {
    for (const answer of [() => new Response('abcde'), () => new Response('', { status: 404 })]) {
        const { store } = setup({ respond: (url) => (url === '/attachments/2/preview' ? answer() : undefined) });
        await assert.rejects(save(store, threeFiles()), (error) => {
            assert.equal(error.code, 'files');
            assert.deepEqual(error.files, ['datei-2.mp3']);
            return true;
        });
        assert.equal(await store.responseFor(2, 'preview', null), null);
        assert.notEqual(await store.responseFor(3, 'preview', null), null);
        assert.equal((await store.projectState(1)).status, 'partial');
    }
});

test('Serverfehler und Netzabbruch beenden den Lauf, ohne etwas zu speichern', async () => {
    const failing = setup({
        respond: (url) => (url === '/attachments/2/preview' ? new Response('abcd', { status: 500 }) : undefined),
    });
    await rejectsWith(save(failing.store, threeFiles()), 'network');
    assert.equal(await failing.store.responseFor(2, 'preview', null), null);
    assert.equal(await failing.store.responseFor(3, 'preview', null), null);

    const { store } = setup({
        respond: (url) => {
            if (url === '/attachments/2/preview') {
                throw new TypeError('Failed to fetch');
            }
        },
    });
    await rejectsWith(save(store, threeFiles()), 'network');
});

test('Voller Speicher wird als solcher gemeldet', async () => {
    const { store, caches } = setup();
    caches.failPut = (name, key) => key === '/attachments/2';
    await rejectsWith(save(store, threeFiles()), 'quota');
    assert.equal((await store.projectState(1)).status, 'partial');
});

test('Zu wenig geschätzter Platz verhindert das Laden', async () => {
    const { store, fetched } = setup({ estimate: { quota: 100, usage: 95 } });
    await rejectsWith(save(store, threeFiles()), 'quota');
    assert.deepEqual(fetched, []);
    assert.equal((await store.projectState(1)).status, 'none');
});

test('Zweiter gleichzeitiger Lauf wird abgewiesen', async () => {
    const { store } = setup();
    const first = save(store, threeFiles());
    await rejectsWith(save(store, threeFiles()), 'busy');
    await first;
    assert.equal((await store.projectState(1)).status, 'complete');
});

test('Neue Datei wird gemeldet, nicht geladen', async () => {
    const { store, attachments } = setup();
    await save(store, threeFiles());
    const before = attachments().length;

    const changed = manifestOf([project(1, [song(1, [group('audio', [file(1), file(2), file(3), file(4)])])])]);
    await store.sync(changed);

    const state = await store.projectState(1);
    assert.equal(state.status, 'outdated');
    assert.equal(state.newFiles, 1);
    assert.equal(attachments().length, before);
});

test('Aktualisieren lässt den alten Stand nutzbar, bis der neue vollständig ist', async () => {
    let broken = true;
    const { store } = setup({
        respond: (url) => (broken && url === '/attachments/4/preview' ? new Response('', { status: 500 }) : undefined),
    });
    await save(store, threeFiles());
    const changed = manifestOf([project(1, [song(1, [group('audio', [file(2), file(3), file(4)])])])]);

    await rejectsWith(save(store, changed), 'network');
    const kept = (await store.readIndex()).projects[1].active.songs[0].groups[0].files.map((entry) => entry.id);
    assert.deepEqual(kept, [1, 2, 3]);
    assert.notEqual(await store.responseFor(1, 'preview', null), null);

    broken = false;
    await save(store, changed);
    assert.equal((await store.projectState(1)).status, 'complete');
    assert.equal(await store.responseFor(1, 'preview', null), null);
});

test('Geteilte Datei bleibt, solange ein Projekt sie braucht', async () => {
    const both = manifestOf([
        project(1, [song(1, [group('audio', [file(1), file(2)])])]),
        project(2, [song(1, [group('audio', [file(1)])])]),
    ]);
    const { store, attachments } = setup();
    await save(store, both, 1);
    await save(store, both, 2);
    assert.equal(attachments().length, 2);

    await store.removeProject(1);
    assert.notEqual(await store.responseFor(1, 'preview', null), null);
    assert.equal(await store.responseFor(2, 'preview', null), null);

    await store.removeProject(2);
    assert.equal(await store.responseFor(1, 'preview', null), null);
});

test('Beim Abgleich verschwindet ein entzogenes Projekt samt Dateien', async () => {
    const both = manifestOf([
        project(1, [song(1, [group('audio', [file(1), file(2)])])]),
        project(2, [song(2, [group('audio', [file(3)])])]),
    ]);
    const { store } = setup();
    await save(store, both, 1);
    await save(store, both, 2);

    await store.sync(manifestOf([
        { ...project(1, [song(1, [group('audio', [file(1), file(2)])])]), name: 'Neuer Name' },
    ]));

    assert.equal((await store.projectState(2)).status, 'none');
    assert.equal(await store.responseFor(3, 'preview', null), null);
    assert.equal((await store.projectState(1)).status, 'complete');
    assert.equal((await store.readIndex()).projects[1].name, 'Neuer Name');

    // Hat das Projekt gar keine Dateien mehr, gibt es auch nichts zu aktualisieren.
    await store.sync(manifestOf([project(1, [song(1, [])])]));
    assert.equal((await store.projectState(1)).status, 'none');
});

test('Eine ersetzte Datei bleibt bis zum Aktualisieren nutzbar und zählt als eine Änderung', async () => {
    const { store } = setup();
    await save(store, threeFiles());
    const replaced = manifestOf([project(1, [song(1, [group('audio', [file(1), file(2), file(4)])])])]);
    await store.sync(replaced);

    let state = await store.projectState(1);
    assert.equal(state.status, 'outdated');
    assert.equal(state.newFiles, 1);
    assert.notEqual(await store.responseFor(3, 'preview', null), null);

    // Auch ohne Nachfolger verschwindet nichts, bevor jemand auf "Aktualisieren" drückt.
    await store.sync(manifestOf([project(1, [song(1, [group('audio', [file(1), file(2)])])])]));
    assert.equal((await store.projectState(1)).newFiles, 1);
    assert.notEqual(await store.responseFor(3, 'preview', null), null);

    await save(store, replaced);
    state = await store.projectState(1);
    assert.equal(state.status, 'complete');
    assert.equal(await store.responseFor(3, 'preview', null), null);
});

test('Ein Abgleich in einem anderen Tab macht ein ladendes Projekt nicht fälschlich vollständig', async () => {
    const later = manifestOf([project(1, [song(1, [group('audio', [file(1), file(2), file(3), file(4)])])])]);
    const { store } = setup({
        respond: async (url) => {
            if (url === '/attachments/2/preview') {
                await store.sync(later);
            }
        },
    });
    await save(store, threeFiles());
    await store.verify();
    assert.equal((await store.projectState(1)).bytes, 12);

    await store.sync(later);
    const state = await store.projectState(1);
    assert.equal(state.status, 'outdated');
    assert.equal(state.newFiles, 1);
});

test('Eine später hinzugekommene Dateiart wird gemeldet, eine abgewählte nicht', async () => {
    const sheet = group('sheet', [file(1)]);
    const other = group('other', [file(9)]);
    const later = manifestOf([project(1, [song(1, [sheet, other, group('audio', [file(2), file(3)])])])]);
    const { store } = setup();
    await save(store, manifestOf([project(1, [song(1, [sheet, other])])]), 1, { kinds: ['sheet'] });
    await store.sync(manifestOf([project(1, [song(1, [sheet, other])])]));
    assert.equal((await store.projectState(1)).status, 'complete');

    await store.sync(later);
    const state = await store.projectState(1);
    assert.equal(state.status, 'outdated');
    assert.equal(state.newFiles, 2);
    assert.deepEqual(state.newKinds, ['audio']);

    // Fortsetzen ohne neue Auswahl: Die Dateiart darf nicht still als gesehen gelten.
    await save(store, later, 1, { kinds: ['sheet'] });
    await store.sync(later);
    assert.deepEqual((await store.projectState(1)).newKinds, ['audio']);

    await save(store, later, 1, { kinds: ['sheet'], offered: ['sheet', 'other', 'audio'] });
    await store.sync(later);
    assert.equal((await store.projectState(1)).status, 'complete');
});

test('Die Reihenfolge der Projekte kommt aus der Dateiliste', async () => {
    const first = project(1, [song(1, [group('audio', [file(1)])])]);
    const second = project(2, [song(2, [group('audio', [file(2)])])]);
    const { store } = setup();
    await save(store, manifestOf([second, first]), 1);
    assert.equal((await store.readIndex()).projects[1].position, 1);
    await store.sync(manifestOf([first, second]));
    assert.equal((await store.readIndex()).projects[1].position, 0);
});

test('Fehlende Datei macht das Projekt unvollständig', async () => {
    const { store, caches } = setup();
    await save(store, threeFiles());
    await store.verify();
    assert.equal((await store.projectState(1)).status, 'complete');

    await (await caches.open('chor-offline-files')).delete('/attachments/2');
    await store.verify();
    assert.equal((await store.projectState(1)).status, 'partial');
});

test('Löschen während des Ladens gewinnt', async () => {
    const { store, caches } = setup({
        respond: async (url) => {
            if (url === '/attachments/2/preview') {
                await store.purge();
            }
        },
    });
    await rejectsWith(save(store, threeFiles()), 'aborted');
    assert.deepEqual(await caches.keys(), []);
});

test('Löschen beim Laden der Oberfläche gewinnt ebenso', async () => {
    const { store, caches } = setup({
        respond: async (url) => {
            if (url === '/offline') {
                await store.purge();
            }
        },
    });
    await rejectsWith(save(store, threeFiles()), 'aborted');
    assert.deepEqual(await caches.keys(), []);
});

test('Wird das Projekt während des Ladens entfernt, bleiben keine Dateien liegen', async () => {
    const both = manifestOf([
        project(1, [song(1, [group('audio', [file(1), file(2)])])]),
        project(2, [song(2, [group('audio', [file(3)])])]),
    ]);
    const { store } = setup({
        respond: async (url) => {
            if (url === '/attachments/2/preview') {
                await store.removeProject(1);
            }
        },
    });
    await save(store, both, 2);
    await rejectsWith(save(store, both, 1), 'aborted');
    assert.equal(await store.responseFor(1, 'preview', null), null);
    assert.equal(await store.responseFor(2, 'preview', null), null);
    assert.notEqual(await store.responseFor(3, 'preview', null), null);
});

test('Löschen lässt fremde Speicher in Ruhe', async () => {
    const { store, caches } = setup();
    await caches.open('etwas-anderes');
    await save(store, threeFiles());
    await store.purge();
    assert.deepEqual(await caches.keys(), ['etwas-anderes']);
});

test('Andere Person löscht alles, dieselbe nichts', async () => {
    const { store, caches } = setup();
    await save(store, threeFiles());
    await store.purgeIfForeign(7);
    assert.equal((await store.projectState(1)).status, 'complete');

    await store.purgeIfForeign(8);
    assert.deepEqual(await caches.keys(), []);
});

test('Neue Oberfläche ersetzt die alte erst, wenn sie ganz geladen ist', async () => {
    let broken = true;
    const { store, caches } = setup({
        respond: (url) => (broken && url === '/js/a.js?v=2' ? new Response('', { status: 500 }) : undefined),
    });
    await save(store, threeFiles());
    assert.equal(await (await store.shellResponse('/js/a.js?v=1')).text(), 'shell /js/a.js?v=1');

    const next = { version: 'v2', urls: ['/offline', '/js/a.js?v=2'] };
    await rejectsWith(store.refreshShell(next), 'network');
    assert.notEqual(await store.shellResponse('/js/a.js?v=1'), null);
    assert.equal(await caches.has('chor-offline-shell-v2'), false);

    broken = false;
    await store.refreshShell(next);
    assert.notEqual(await store.shellResponse('/js/a.js?v=2'), null);
    assert.equal(await caches.has('chor-offline-shell-v1'), false);
});

test('Ohne gespeicherte Projekte gibt es weder Oberfläche noch neuen Speicher', async () => {
    const { store, caches } = setup();
    assert.equal(await store.readIndex(), null);
    assert.equal(await store.shellResponse('/offline'), null);
    assert.equal(await store.responseFor(1, 'preview', null), null);
    await store.verify();
    await store.sync(threeFiles());
    assert.deepEqual(await caches.keys(), []);
});
