import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { isDownloadPath, fileNameFromDisposition, fetchAndShare } = require('../../public/js/app-download.js');

// In der installierten App auf iPhone/iPad zeigt iOS einen Download im App-Fenster
// an, ohne Zurück-Knopf - man sitzt im PDF fest. Darum lädt app-download.js die
// Datei dort selbst und öffnet das Teilen-Menü. Liefert der Server keine Datei,
// wird normal navigiert, damit Fehler- oder Anmeldeseite mit Menü erscheinen.

test('Download-Adressen werden erkannt', () => {
    for (const path of [
        '/attachments/12/download',
        '/files/7/download',
        '/files/versions/3/download',
        '/files/folders/5/zip',
        '/s/abcdefghijklmnopqrstuvwxyz012345/download',
    ]) {
        assert.equal(isDownloadPath(path), true, path);
    }
});

test('Seiten, Vorschau und Sicherungen sind keine abgefangenen Downloads', () => {
    for (const path of [
        '/downloads',
        '/files/7',
        '/files/7/preview',
        '/attachments/12/preview',
        '/backups/2026_12_01/download',
        '/attachments/12/download/extra',
    ]) {
        assert.equal(isDownloadPath(path), false, path);
    }
});

test('Dateiname: filename* mit Umlauten vor dem einfachen Namen', () => {
    const header = 'attachment; filename="Gruesse.pdf"; filename*=UTF-8\'\'Gr%C3%BC%C3%9Fe%20Sopran.pdf'; // naming:ascii
    assert.equal(fileNameFromDisposition(header, 'Datei'), 'Grüße Sopran.pdf');
});

test('Dateiname: ohne filename* der einfache, ohne beides der Ersatzname', () => {
    assert.equal(fileNameFromDisposition('attachment; filename="Noten.pdf"', 'Datei'), 'Noten.pdf');
    assert.equal(fileNameFromDisposition('attachment', 'Datei'), 'Datei');
    assert.equal(fileNameFromDisposition('attachment; filename*=UTF-8\'\'%E0%A4%A', 'Datei'), 'Datei');
});

function fakeResponse({ ok = true, disposition = 'attachment; filename="Noten.pdf"', type = 'application/pdf' } = {}) {
    const headers = new Headers();
    if (disposition !== null) {
        headers.set('Content-Disposition', disposition);
    }
    return { ok, headers, blob: async () => new Blob(['%PDF'], { type }) };
}

function deps(overrides = {}) {
    const calls = { fetch: [], share: [] };
    return {
        calls,
        fetch: async (url, init) => {
            calls.fetch.push({ url, init });
            return fakeResponse();
        },
        File,
        canShare: () => true,
        share: async (data) => {
            calls.share.push(data);
        },
        ...overrides,
    };
}

test('Datei wird mit Sitzung geladen und mit ihrem Namen geteilt', async () => {
    const d = deps();
    const result = await fetchAndShare('/attachments/12/download', d);

    assert.equal(result.outcome, 'shared');
    assert.equal(d.calls.fetch[0].init.credentials, 'same-origin');
    assert.equal(d.calls.share.length, 1);
    const [file] = d.calls.share[0].files;
    assert.equal(file.name, 'Noten.pdf');
    assert.equal(file.type, 'application/pdf');
});

test('Fehlerantwort, Anmeldeseite oder Netzfehler: normal navigieren', async () => {
    const notFound = deps({ fetch: async () => fakeResponse({ ok: false }) });
    assert.equal((await fetchAndShare('/files/1/download', notFound)).outcome, 'navigate');

    // Abgelaufene Sitzung: fetch folgt der Weiterleitung und bekommt HTML ohne Anhang-Kopf.
    const login = deps({ fetch: async () => fakeResponse({ disposition: null, type: 'text/html' }) });
    assert.equal((await fetchAndShare('/files/1/download', login)).outcome, 'navigate');
    assert.equal(login.calls.share.length, 0);

    const offline = deps({ fetch: async () => { throw new TypeError('Load failed'); } });
    assert.equal((await fetchAndShare('/files/1/download', offline)).outcome, 'navigate');
});

test('Dateityp nicht teilbar: normal navigieren', async () => {
    const d = deps({ canShare: () => false });
    assert.equal((await fetchAndShare('/files/1/download', d)).outcome, 'navigate');
    assert.equal(d.calls.share.length, 0);
});

test('Antippen zu lange her: Datei bleibt für ein zweites Antippen bereit', async () => {
    const error = new Error('not allowed');
    error.name = 'NotAllowedError';
    const d = deps({ share: async () => { throw error; } });

    const result = await fetchAndShare('/attachments/12/download', d);

    assert.equal(result.outcome, 'needs-tap');
    assert.equal(result.file.name, 'Noten.pdf');
});

test('Teilen-Menü ohne Auswahl geschlossen: kein zweiter Anlauf, keine Navigation', async () => {
    const error = new Error('aborted');
    error.name = 'AbortError';
    const d = deps({ share: async () => { throw error; } });

    assert.equal((await fetchAndShare('/attachments/12/download', d)).outcome, 'shared');
});
