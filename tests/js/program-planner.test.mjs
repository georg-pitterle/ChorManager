import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';

const require = createRequire(import.meta.url);
const { computeStarts, computeParts, computeEnd, createSaveQueue, isDraft, insertionSlots } = require('../../public/js/program-planner.js');
const cases = JSON.parse(readFileSync(new URL('../Fixtures/program-timeline-cases.json', import.meta.url), 'utf8'));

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

// Teile zwischen den Pausen und Ende gegen Terminende: derselbe Fallkatalog wie
// ProgramTimelineTest auf dem Server.
test('gemeinsamer Fallkatalog: Teile und Ende wie auf dem Server', () => {
    for (const c of cases) {
        assert.deepEqual(computeParts(c.items), c.parts, c.name);
        assert.deepEqual(
            computeEnd(c.start, c.end, c.allDay, c.items),
            { endClock: c.endClock, overrunMinutes: c.overrunMinutes },
            c.name
        );
    }
});

test('Speichern: eine Zeile schickt nie zwei Anfragen gleichzeitig, der letzte Stand gewinnt', async () => {
    const sent = [];
    const resolvers = [];
    const queue = createSaveQueue((payload) => {
        sent.push(payload);
        return new Promise((resolve) => resolvers.push(resolve));
    });

    const first = queue.push({ title: 'A' });
    const second = queue.push({ title: 'B' });
    const third = queue.push({ title: 'C' });
    assert.equal(sent.length, 1, 'während die erste läuft, geht keine zweite raus');

    resolvers[0]('erste');
    assert.equal(await first, 'erste');
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(sent, [{ title: 'A' }, { title: 'C' }], 'B wird übersprungen');

    resolvers[1]('zweite');
    assert.equal(await second, 'zweite', 'wer übersprungen wurde, bekommt das Ergebnis des letzten Stands');
    assert.equal(await third, 'zweite');
});

test('Speichern: ein Fehler erreicht alle, die auf diesen Stand warten, und die nächste Sendung geht wieder raus', async () => {
    let fail = true;
    const queue = createSaveQueue(() => (fail ? Promise.reject(new Error('Netz')) : Promise.resolve('ok')));

    await assert.rejects(queue.push({ title: 'A' }), /Netz/);
    fail = false;
    assert.equal(await queue.push({ title: 'B' }), 'ok');
});

test('Entwurf: Lied (extern) und Sonstiges warten auf einen Titel', () => {
    assert.equal(isDraft('external_song', ''), true);
    assert.equal(isDraft('other', '   '), true);
    assert.equal(isDraft('other', 'Blumen'), false);
    for (const type of ['break', 'changeover', 'speech', 'song']) {
        assert.equal(isDraft(type, ''), false, type);
    }
});

test('Einfügestellen: vor dem ersten, zwischen allen und nach dem letzten Punkt', () => {
    assert.deepEqual(insertionSlots(0), [1]);
    assert.deepEqual(insertionSlots(3), [1, 2, 3, 4]);
});
