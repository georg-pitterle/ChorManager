import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { computeStarts } = require('../../public/js/program-planner.js');

// Nach dem Umsortieren rechnet der Browser die Beginnzeiten selbst neu, statt die
// Seite neu zu laden. Er muss dabei genau rechnen wie ProgramTimeline auf dem
// Server: Terminbeginn plus Dauern davor, auf die Minute gerundet; nach einem
// Punkt ohne Dauer ist jede weitere Zeit nur geschätzt.

test('Zeiten addieren sich ab dem Terminbeginn, auf die Minute gerundet', () => {
    assert.deepEqual(computeStarts('19:30', [210, 120, 90]), [
        { time: '19:30', estimated: false },
        { time: '19:34', estimated: false },
        { time: '19:36', estimated: false },
    ]);
});

test('nach einem Punkt ohne Dauer sind die Zeiten geschätzt', () => {
    assert.deepEqual(computeStarts('19:30', [210, null, 900, 60]), [
        { time: '19:30', estimated: false },
        { time: '19:34', estimated: false },
        { time: '19:34', estimated: true },
        { time: '19:49', estimated: true },
    ]);
});

test('über Mitternacht geht es am Ziffernblatt weiter', () => {
    assert.deepEqual(computeStarts('23:50', [1200, 60]).map((start) => start.time), ['23:50', '00:10']);
});

test('ohne Terminbeginn gibt es keine Zeiten', () => {
    assert.deepEqual(computeStarts('', [60, null]), [
        { time: null, estimated: false },
        { time: null, estimated: false },
    ]);
});
