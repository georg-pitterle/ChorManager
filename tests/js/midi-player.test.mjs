import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const {
    notesFromMidi,
    synthKindFor,
    drumClassFor,
    startOffsetFor,
    scheduleFrom,
    songPosition,
} = require('../../public/js/midi-player.js');

// Der eigene MIDI-Player ersetzt html-midi-player samt @magenta/music. Klang
// und Zeiten folgen Magentas einfachem Player: dieselbe Zerlegung über
// @tonejs/midi, dieselbe Wahl des Synthesizers, dieselbe Schlagzeug-Zuordnung.

function track(program, percussion, notes) {
    return { instrument: { number: program, percussion }, notes };
}

test('Noten aller Spuren mit Zeit, Dauer, Tonhöhe und Anschlag', () => {
    const midi = {
        tracks: [
            track(52, false, [{ midi: 60, time: 0, duration: 1, velocity: 0.5 }]),
            track(0, false, []),
            track(33, false, [{ midi: 40, time: 2, duration: 0.5, velocity: 1 }]),
        ],
    };

    const { notes, duration } = notesFromMidi(midi);

    assert.equal(notes.length, 2);
    assert.deepEqual(notes[0], { time: 0, duration: 1, pitch: 60, velocity: 64 / 127, program: 52, isDrum: false });
    assert.equal(notes[1].pitch, 40);
    assert.equal(notes[1].program, 33);
    assert.equal(duration, 2.5);
});

test('Anschlag bleibt zwischen 0 und 1, auch beim lautesten Ton', () => {
    const { notes } = notesFromMidi({ tracks: [track(0, false, [{ midi: 60, time: 0, duration: 1, velocity: 1 }])] });

    assert.equal(notes[0].velocity, 1);
});

test('Datei ohne Noten hat die Dauer 0', () => {
    assert.deepEqual(notesFromMidi({ tracks: [] }), { notes: [], duration: 0 });
});

test('Synthesizer: Schlagzeug, Bass-Programme 32-39, sonst der mehrstimmige', () => {
    assert.equal(synthKindFor({ isDrum: true, program: 33 }), 'drum');
    assert.equal(synthKindFor({ isDrum: false, program: 32 }), 'bass');
    assert.equal(synthKindFor({ isDrum: false, program: 39 }), 'bass');
    assert.equal(synthKindFor({ isDrum: false, program: 31 }), 'poly');
    assert.equal(synthKindFor({ isDrum: false, program: 40 }), 'poly');
    assert.equal(synthKindFor({ isDrum: false, program: 52 }), 'poly');
});

test('Schlagzeug: Tonhöhen landen beim selben Instrument wie bei Magenta', () => {
    assert.equal(drumClassFor(36), 0);
    assert.equal(drumClassFor(35), 0);
    assert.equal(drumClassFor(38), 1);
    assert.equal(drumClassFor(42), 2);
    assert.equal(drumClassFor(46), 3);
    assert.equal(drumClassFor(45), 4);
    assert.equal(drumClassFor(48), 5);
    assert.equal(drumClassFor(50), 6);
    assert.equal(drumClassFor(49), 7);
    assert.equal(drumClassFor(51), 8);
});

test('Schlagzeug: unbekannte Tonhöhe wird übergangen statt abzubrechen', () => {
    assert.equal(drumClassFor(20), null);
});

test('Start: von der Position aus, nach der letzten Note wieder von vorn', () => {
    const notes = [{ time: 0 }, { time: 10 }];

    assert.equal(startOffsetFor(notes, 5), 5);
    assert.equal(startOffsetFor(notes, 9.99), 9.99);
    assert.equal(startOffsetFor(notes, 10), 0);
    assert.equal(startOffsetFor(notes, 12), 0);
    assert.equal(startOffsetFor([], 3), 0);
});

test('Zeitplan: ab der Position, Abstände und Dauern im gewählten Tempo', () => {
    const notes = [
        { time: 0, duration: 1, pitch: 60 },
        { time: 4, duration: 2, pitch: 62 },
        { time: 6, duration: 1, pitch: 64 },
    ];

    const events = scheduleFrom(notes, 4, 0.5);

    assert.deepEqual(events.map((e) => [e.at, e.duration, e.note.pitch]), [[0, 4, 62], [4, 2, 64]]);
});

test('Liedposition läuft im gewählten Tempo weiter und endet am Schluss', () => {
    assert.equal(songPosition(10, 4, 0.5, 100), 12);
    assert.equal(songPosition(10, 4, 1.5, 100), 16);
    assert.equal(songPosition(90, 20, 1, 100), 100);
});
