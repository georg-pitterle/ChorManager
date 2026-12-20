import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { formatTime, PLAYBACK_RATES, createPlaybackRegistry, clampPosition } = require('../../public/js/media-player.js');

// Übe-Audio und MIDI-Datei teilen sich eine Bedienleiste. Die Zeitanzeige
// folgt dem bisherigen MIDI-Player: m:ss, ab einer Stunde h:mm:ss.

test('Zeitanzeige: Minuten und Sekunden, ab einer Stunde mit Stunden', () => {
    assert.equal(formatTime(0), '0:00');
    assert.equal(formatTime(9.9), '0:09');
    assert.equal(formatTime(75), '1:15');
    assert.equal(formatTime(600), '10:00');
    assert.equal(formatTime(3725), '1:02:05');
});

test('Zeitanzeige: unbekannte Dauer zeigt 0:00 statt NaN', () => {
    assert.equal(formatTime(Number.NaN), '0:00');
    assert.equal(formatTime(Infinity), '0:00');
    assert.equal(formatTime(-3), '0:00');
});

test('Tempo: dieselben Stufen wie im Menü des Browser-Abspielers, 0,25× bis 2×', () => {
    assert.deepEqual(PLAYBACK_RATES, [0.25, 0.5, 0.75, 1, 1.25, 1.5, 1.75, 2]);
});

test('Position bleibt zwischen Anfang und Ende', () => {
    assert.equal(clampPosition(-1, 100), 0);
    assert.equal(clampPosition(50, 100), 50);
    assert.equal(clampPosition(120, 100), 100);
    assert.equal(clampPosition(Number.NaN, 100), 0);
});

test('Es spielt immer nur ein Abspieler: ein Start hält den bisherigen an', () => {
    const registry = createPlaybackRegistry();
    const stopped = [];
    const first = { playing: true, stop: () => stopped.push('first') };
    const second = { playing: true, stop: () => stopped.push('second') };

    registry.claim(first);
    registry.claim(second);

    assert.deepEqual(stopped, ['first']);
});

test('Derselbe Abspieler hält sich beim erneuten Start nicht selbst an', () => {
    const registry = createPlaybackRegistry();
    const stopped = [];
    const player = { playing: true, stop: () => stopped.push('player') };

    registry.claim(player);
    registry.claim(player);

    assert.deepEqual(stopped, []);
});

// Ein Abspieler, der noch lädt, spielt noch nicht - spielte nach dem Laden aber
// los. Er wird deshalb genauso verdrängt; stop() bricht dort das Laden ab.
test('Ein noch ladender Abspieler wird beim Start eines anderen ebenfalls angehalten', () => {
    const registry = createPlaybackRegistry();
    const stopped = [];
    const loading = { playing: false, stop: () => stopped.push('loading') };

    registry.claim(loading);
    registry.claim({ playing: false, stop: () => {} });

    assert.deepEqual(stopped, ['loading']);
});

test('Wer nicht mehr der aktuelle Abspieler ist, erfährt es', () => {
    const registry = createPlaybackRegistry();
    const first = { playing: false, stop: () => {} };
    const second = { playing: false, stop: () => {} };

    registry.claim(first);
    assert.equal(registry.isCurrent(first), true);
    registry.claim(second);
    assert.equal(registry.isCurrent(first), false);
    assert.equal(registry.isCurrent(second), true);
});
