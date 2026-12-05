import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { parseVoiceGroupIds, choiceState } = require('../../public/js/voice-group-list-projects.js');

// Der Dialog "Neue Liste" bot bisher die Projekte aller zugänglichen Stimmgruppen an,
// geprüft wurde beim Speichern aber gegen die gewählte Gruppe allein. Wer mehrere
// Gruppen betreut, bekam "Dieses Projekt passt nicht zur Stimmgruppe" und verlor den
// eingegebenen Titel - im ungünstigsten Fall durch die Vorauswahl allein. Das
// Projektfeld folgt deshalb jetzt der gewählten Stimmgruppe.

const choices = [
    { id: '7', voiceGroupIds: [1] },
    { id: '8', voiceGroupIds: [1, 2] },
    { id: '9', voiceGroupIds: [2] },
];

test('Stimmgruppen aus dem data-Attribut, Leerraum und Unsinn fallen weg', () => {
    assert.deepEqual(parseVoiceGroupIds('1 2'), [1, 2]);
    assert.deepEqual(parseVoiceGroupIds('  3   7  '), [3, 7]);
    assert.deepEqual(parseVoiceGroupIds(''), []);
    assert.deepEqual(parseVoiceGroupIds(undefined), []);
    assert.deepEqual(parseVoiceGroupIds('1 x 0 -2'), [1]);
});

test('Angeboten wird nur, was zur gewählten Stimmgruppe gehört', () => {
    assert.deepEqual(choiceState(choices, 1, '').allowed.map((choice) => choice.id), ['7', '8']);
    assert.deepEqual(choiceState(choices, 2, '').allowed.map((choice) => choice.id), ['8', '9']);
});

test('Eine Auswahl, die zur Gruppe passt, bleibt stehen', () => {
    assert.equal(choiceState(choices, 1, '8').selected, '8');
    assert.equal(choiceState(choices, 2, '9').selected, '9');
});

// Genau hier lag der Fehler: Vorausgewählt war das laufende Projekt der Gesamtauswahl.
// Passte es nicht zur Stimmgruppe, scheiterte das Anlegen, ohne dass jemand das
// Projektfeld angefasst hatte.
test('Eine Auswahl, die nicht zur Gruppe passt, fällt auf "Ohne Projekt"', () => {
    assert.equal(choiceState(choices, 2, '7').selected, '');
    assert.equal(choiceState(choices, 1, '9').selected, '');
});

test('Eine Stimmgruppe ohne Projekt behält nur "Ohne Projekt"', () => {
    const state = choiceState(choices, 3, '8');

    assert.deepEqual(state.allowed, []);
    assert.equal(state.selected, '');
});

// Ohne gewählte Stimmgruppe - das Feld fehlt, wenn es nur eine gibt - bleibt die
// Auswahl, wie der Server sie geliefert hat. Sie ist dann schon die der einen Gruppe.
test('Ohne Stimmgruppe bleibt die Auswahl des Servers unverändert', () => {
    const state = choiceState(choices, 0, '9');

    assert.deepEqual(state.allowed, choices);
    assert.equal(state.selected, '9');
});
