import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { normalizeSelection, matchesAny, summaryText } = require('../../public/js/table-plugins/multi-select-filter.js');

// Mehrfachauswahl in Tabellenfiltern: innerhalb eines Filters "oder", leere Auswahl
// heißt "alle". Gemerkte Einzelwerte aus der Zeit vor der Mehrfachauswahl kommen als
// Zeichenkette aus dem localStorage und dürfen nicht verloren gehen.

test('Ein gemerkter Einzelwert wird zur Auswahl mit diesem Wert', () => {
    assert.deepEqual(normalizeSelection('accepted', null), ['accepted']);
});

test('Leerer gemerkter Wert ist keine Auswahl', () => {
    assert.deepEqual(normalizeSelection('', null), []);
    assert.deepEqual(normalizeSelection(undefined, null), []);
});

test('Werte werden vereinheitlicht und doppelte entfernt', () => {
    assert.deepEqual(normalizeSelection([' Noten ', 'noten', 'Material'], null), ['noten', 'material']);
});

test('Werte ohne Option fallen weg', () => {
    assert.deepEqual(normalizeSelection(['7', '9'], ['7', '8']), ['7']);
});

test('Ohne Auswahl trifft jede Zeile', () => {
    assert.equal(matchesAny([], ['x']), true);
    assert.equal(matchesAny([], []), true);
});

test('Mit Auswahl trifft eine Zeile, wenn einer ihrer Werte gewählt ist', () => {
    assert.equal(matchesAny(['a', 'b'], ['c', 'b']), true);
    assert.equal(matchesAny(['a', 'b'], ['c']), false);
    assert.equal(matchesAny(['a'], []), false);
});

test('Der Knopf nennt "Alle", den einen Wert oder die Anzahl', () => {
    const options = [{ value: 'a', label: 'angefragt' }, { value: 'b', label: 'zugesagt' }];
    assert.equal(summaryText('Zustand', [], options), 'Zustand: Alle');
    assert.equal(summaryText('Zustand', ['b'], options), 'Zustand: zugesagt');
    assert.equal(summaryText('Zustand', ['a', 'b'], options), 'Zustand: 2 gewählt');
});
