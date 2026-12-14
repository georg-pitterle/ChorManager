import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { resolvePushTarget } = require('../../public/js/push-target.js');

// Ein Klick auf eine Push-Nachricht öffnet den Link aus der Nutzlast. Der kommt
// zwar vom eigenen Server, aber der Service Worker vertraut ihm trotzdem nur,
// wenn er auf dieselbe Origin zeigt - sonst landet man auf der Startseite.

const ORIGIN = 'https://chor.example';

test('Relativer Pfad wird zur Adresse auf der eigenen Origin', () => {
    assert.equal(resolvePushTarget('/events/5', ORIGIN), 'https://chor.example/events/5');
});

test('Fremde Origin führt auf die Startseite', () => {
    assert.equal(resolvePushTarget('https://evil.example/x', ORIGIN), 'https://chor.example/');
});

test('Protokollrelative Adresse einer fremden Origin führt auf die Startseite', () => {
    assert.equal(resolvePushTarget('//evil.example/x', ORIGIN), 'https://chor.example/');
});

test('Fehlender Link führt auf die Startseite', () => {
    assert.equal(resolvePushTarget(undefined, ORIGIN), 'https://chor.example/');
});

test('Absolute Adresse der eigenen Origin bleibt erhalten', () => {
    assert.equal(resolvePushTarget('https://chor.example/polls/3?x=1', ORIGIN), 'https://chor.example/polls/3?x=1');
});
