import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { shouldRenewLock } = require('../../public/js/newsletters-edit.js');

// Die Bearbeiten-Seite gibt ihre Sperre ab, sobald sie verborgen wird - das ist der einzige
// Zeitpunkt, an dem die Anfrage noch sicher hinausgeht. Das Verlängern muss dann schweigen,
// sonst holt ein im Hintergrund vergessener Tab die gerade abgegebene Sperre zehn Minuten
// später wieder zurück.
//
// Eine Schonfrist, die die Sperre über das Verbergen hinaus hielte, stand in Review-Lauf 119
// zur Entscheidung und ist gemessen gescheitert - siehe den Kommentar an der Freigabe in
// public/js/newsletters-edit.js. Dass hier nach der Sichtbarkeit gefragt wird und nicht nach
// einer abgegebenen Sperre, ist deshalb Absicht.

test('Newsletter-Sperre: der offene, sichtbare Editor verlängert', () => {
    assert.equal(shouldRenewLock('visible', true), true);
});

test('Newsletter-Sperre: ein verborgener Tab verlängert nicht', () => {
    assert.equal(shouldRenewLock('hidden', true), false);
});

test('Newsletter-Sperre: ohne Formular im Dokument wird nicht verlängert', () => {
    assert.equal(shouldRenewLock('visible', false), false);
    assert.equal(shouldRenewLock('hidden', false), false);
});
