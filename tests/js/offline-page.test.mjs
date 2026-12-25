import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { visibleProjects, isModalPreviewable } = require('../../public/js/offline-page.js');

// Welche Projekte die Offline-Seite zeigt: jede Datei, die da ist, und dazu ehrlich, ob
// das Projekt vollständig ist.

const songs = (...ids) => ids.map((id) => ({
    id, title: 'Lied ' + id, credits: '', groups: [{ kind: 'audio', label: 'Übe-Audio', files: [{ id }] }],
}));
const entry = (id, name, active, pending = null, newFiles = 0) => ({ id, name, newFiles, active, pending });
const part = (...ids) => ({ kinds: ['audio'], songs: songs(...ids) });
const indexOf = (...entries) => ({
    userId: 7, shellVersion: 'v1', projects: Object.fromEntries(entries.map((item) => [item.id, item])),
});

const saved = new Set([1, 2]);

test('Ein unvollständiges Projekt zeigt, was da ist, und ist als unvollständig markiert', () => {
    const index = indexOf(
        entry(1, 'Ganz da', part(1)),
        entry(2, 'Halb da', null, part(2, 3)),
        entry(3, 'Nichts da', null, part(4))
    );
    assert.deepEqual(
        visibleProjects(index, saved).map((project) => [
            project.name, project.incomplete, project.songs.map((song) => song.id),
        ]),
        [['Ganz da', false, [1]], ['Halb da', true, [2]], ['Nichts da', true, []]]
    );
});

test('Ein veraltetes Projekt erscheint mit dem Stand, der auf dem Gerät liegt', () => {
    const [project] = visibleProjects(indexOf(entry(1, 'Alt', part(1), part(1, 2), 1)), saved);
    assert.deepEqual(project.songs.map((song) => song.id), [1]);
});

test('Die Projekte stehen in der Reihenfolge von "Probenmaterial", nicht nach Kennung', () => {
    const index = indexOf(
        { ...entry(1, 'Weihnachten', part(1)), position: 1 },
        { ...entry(9, 'Sommer', part(1)), position: 0 }
    );
    assert.deepEqual(visibleProjects(index, saved).map((project) => project.name), ['Sommer', 'Weihnachten']);
});

test('Ohne Verzeichnis und ohne Lieder ist die Liste leer', () => {
    assert.deepEqual(visibleProjects(null, saved), []);
    assert.deepEqual(visibleProjects(indexOf(entry(1, 'Leer', part())), saved), []);
});

test('Eine Vorschau gibt es wie online nicht für MIDI und Unbekanntes', () => {
    assert.equal(isModalPreviewable({ mime: 'application/pdf', previewable: true }), true);
    assert.equal(isModalPreviewable({ mime: 'audio/midi', previewable: true }), false);
    assert.equal(isModalPreviewable({ mime: 'application/zip', previewable: false }), false);
});
