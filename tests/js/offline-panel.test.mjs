import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { formatBytes } = require('../../public/js/offline-store.js');
const { choicesFor, panelView } = require('../../public/js/offline-panel.js');
const { isIos } = require('../../public/js/install-banner.js');

// Der Bereich "Offline verfügbar machen" unter Probenmaterial: Text und Knöpfe je Zustand.

const MB = 1048576;
const view = (state) => panelView({ status: 'none', newFiles: 0, bytes: 0, ...state });

test('Jeder Zustand hat seinen Text und seine Knöpfe', () => {
    const cases = [
        [{}, '', ['choose']],
        [{ status: 'complete', bytes: 449 * MB }, 'Offline · 449,0 MB', ['open', 'remove']],
        [{ status: 'partial' }, 'Nicht vollständig geladen', ['resume', 'remove']],
        [{ status: 'outdated', newFiles: 3 }, '3 Dateien geändert', ['update', 'open', 'remove']],
        [{ status: 'outdated', newFiles: 1 }, '1 Datei geändert', ['update', 'open', 'remove']],
        [{ status: 'partial', loading: { done: 12, total: 48 } }, '12 von 48 Dateien', ['cancel']],
    ];
    for (const [state, label, actions] of cases) {
        const result = view(state);
        assert.equal(result.label, label);
        assert.deepEqual(result.actions, actions);
    }
});

test('Während des Ladens steht der Hinweis, die Seite offen zu lassen', () => {
    assert.equal(
        view({ loading: { done: 0, total: 3 } }).message,
        'Lass diese Seite offen, bis alles geladen ist.'
    );
});

test('Jeder Fehler sagt, was man tun kann', () => {
    const texts = {
        quota: 'Auf dem Gerät ist zu wenig Platz. Wähle weniger Dateiarten oder entferne ein anderes Projekt.',
        network: 'Das Laden wurde unterbrochen. Du kannst es fortsetzen.',
        session: 'Du bist nicht mehr angemeldet. Melde dich neu an und setze das Laden fort.',
        busy: 'Es wird gerade schon etwas geladen. Versuch es gleich noch einmal.',
        aborted: '',
    };
    for (const [error, message] of Object.entries(texts)) {
        assert.equal(view({ status: 'partial', error }).message, message, error);
    }
    assert.equal(
        view({ status: 'partial', error: 'files', failedFiles: ['Alt.pdf', 'Bass.mp3'] }).message,
        'Diese Dateien ließen sich nicht laden: Alt.pdf, Bass.mp3. Alle übrigen sind auf dem Gerät.'
    );
    // Vor dem ersten Speichern gibt es noch nichts fortzusetzen.
    assert.equal(view({ error: 'network' }).message, 'Keine Verbindung. Versuch es später noch einmal.');
    assert.equal(view({ error: 'irgendwas' }).message, 'Das hat nicht geklappt. Versuch es später noch einmal.');
});

test('Im Browser-Tab am iPhone steht der Hinweis auf die installierte App', () => {
    assert.equal(
        view({ iosTab: true }).message,
        'Öffne zuerst die installierte App. Was du hier speicherst, ist dort nicht verfügbar.'
    );
    assert.equal(view({ status: 'complete', iosTab: true }).message, '');
    assert.equal(typeof isIos, 'function');
});

test('Zur Wahl stehen nur vorhandene Dateiarten, "Weitere Dateien" ohne Häkchen', () => {
    const group = (kind, label, size) => ({ kind, label, files: [{ id: size, size }] });
    const project = {
        songs: [
            { groups: [group('other', 'Weitere Dateien', 5), group('audio', 'Übe-Audio', 20)] },
            { groups: [group('sheet', 'Noten', 10), group('audio', 'Übe-Audio', 30)] },
        ],
    };
    assert.deepEqual(choicesFor(project), [
        { kind: 'sheet', label: 'Noten', size: 10, checked: true },
        { kind: 'audio', label: 'Übe-Audio', size: 50, checked: true },
        { kind: 'other', label: 'Weitere Dateien', size: 5, checked: false },
    ]);

    // Beim Aktualisieren gilt die frühere Auswahl; nur Neues kommt dazu.
    const checked = (state) => choicesFor(project, state).filter((entry) => entry.checked).map((entry) => entry.kind);
    assert.deepEqual(checked({ kinds: ['sheet'], newKinds: [] }), ['sheet']);
    assert.deepEqual(checked({ kinds: ['sheet'], newKinds: ['audio', 'other'] }), ['sheet', 'audio']);
    assert.deepEqual(checked({ kinds: ['other'], newKinds: [] }), ['other']);
});

test('Größen stehen wie auf dem Server', () => {
    const cases = { 0: '0 B', 1023: '1023 B', 2048: '2 KB', [1.5 * MB]: '1,5 MB', [2048 * MB]: '2,0 GB' };
    for (const [bytes, text] of Object.entries(cases)) {
        assert.equal(formatBytes(Number(bytes)), text);
    }
});
