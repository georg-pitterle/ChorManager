import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { hasUnsavedChanges, takeoverAction } = require('../../public/js/newsletters-edit.js');

// Übernimmt jemand anderes den Entwurf, während er hier offen ist, lud die Seite bis
// Review-Lauf 119 neu - und verwarf dabei jedes Zeichen seit dem letzten geglückten
// Speichern. Ein Schutz über beforeunload fehlt, und das Speichern kann genau dann nicht
// mehr greifen, weil die Sperre weg ist. Antwort 3A: Bei ungespeichertem Text wird nicht
// mehr neu geladen.

test('Übernahme: ungespeicherter Text wird nicht neu geladen', () => {
    assert.equal(takeoverAction(true, false), 'keep');
    assert.equal(takeoverAction(true, true), 'keep');
});

test('Übernahme: ohne ungespeicherten Text bleibt es beim bisherigen Weg', () => {
    // Da ist nichts zu verlieren, und die Seite soll den neuen Stand zeigen.
    assert.equal(takeoverAction(false, false), 'reload');
    assert.equal(takeoverAction(false, true), 'close');
});

test('Übernahme: geänderter Text seit dem letzten Sichern zählt als ungespeichert', () => {
    assert.equal(hasUnsavedChanges('{"title":"neu"}', '{"title":"alt"}'), true);
});

test('Übernahme: unveränderter Text zählt nicht als ungespeichert', () => {
    assert.equal(hasUnsavedChanges('{"title":"gleich"}', '{"title":"gleich"}'), false);
});

test('Übernahme: ohne bekannten Sicherungsstand gilt der Text als ungespeichert', () => {
    // Vorsicht in die sichere Richtung: Wer nicht weiß, ob gesichert wurde, verwirft nicht.
    // Der Fall tritt auf, bevor runInitialSync() gelaufen ist.
    assert.equal(hasUnsavedChanges('{"title":"irgendwas"}', null), true);
});
