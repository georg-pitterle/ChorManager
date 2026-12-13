import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { followedEndDate, prefillDay } = require('../../public/js/event-time-fields.js');

// "bis" im Termin-Formular folgt "von", solange es niemand selbst gesetzt hat.
// Ein Klick auf einen Kalendertag legt einen Termin an genau diesem Tag an -
// ein "bis" von einem früher abgebrochenen Formular darf daraus keinen
// mehrtägigen Termin machen.

test('"bis" folgt "von", wenn es noch auf dem alten Startdatum stand', () => {
    assert.equal(followedEndDate('2027-03-12', '2027-03-10', '2027-03-10'), '2027-03-12');
});

test('Ein bewusst späteres "bis" bleibt stehen', () => {
    assert.equal(followedEndDate('2027-03-12', '2027-03-14', '2027-03-10'), '2027-03-14');
});

test('"bis" vor dem neuen "von" wird nachgezogen', () => {
    assert.equal(followedEndDate('2027-03-12', '2027-03-11', '2027-03-09'), '2027-03-12');
});

test('Leeres "bis" übernimmt "von"', () => {
    assert.equal(followedEndDate('2027-03-12', '', ''), '2027-03-12');
});

test('Klick auf einen Kalendertag setzt "von" und "bis" auf diesen Tag', () => {
    const start = { value: '2027-03-10' };
    const end = { value: '2027-03-14' };

    prefillDay(start, end, '2027-03-05');

    assert.equal(start.value, '2027-03-05');
    assert.equal(end.value, '2027-03-05');
});

test('Klick in der Wochenansicht (Datum mit Uhrzeit) setzt nur den Tag', () => {
    const start = { value: '' };
    const end = { value: '' };
    prefillDay(start, end, '2030-06-14T10:00:00+02:00');
    assert.equal(start.value, '2030-06-14');
    assert.equal(end.value, '2030-06-14');
});
