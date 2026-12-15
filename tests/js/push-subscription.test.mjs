import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { pushBannerMode, needsSync, workerProblem, stallReason, DISMISS_KEY, SYNC_KEY } = require('../../public/js/push-subscription.js');

// Die Leiste "Benachrichtigungen auf dieses Gerät holen" lädt zu Push ein - aber nur,
// wo das auch klappen kann: Installation hat Push, Browser kann Push, Erlaubnis nicht
// verweigert, Gerät noch nicht angemeldet, nicht weggeklickt. Am iPhone/iPad gibt es
// Push nur in der installierten App; im Browser übernimmt die Installationsleiste.

const base = {
    available: true,
    supported: true,
    standalone: false,
    ios: false,
    permission: 'default',
    subscribed: false,
    dismissed: false,
};

test('Alles bereit: Leiste mit Einschalten-Knopf', () => {
    assert.equal(pushBannerMode(base), 'enable');
});

test('Erlaubnis schon erteilt, aber kein Abo: Leiste erscheint trotzdem', () => {
    assert.equal(pushBannerMode({ ...base, permission: 'granted' }), 'enable');
});

test('Erlaubnis verweigert: keine Leiste', () => {
    assert.equal(pushBannerMode({ ...base, permission: 'denied' }), null);
});

test('Gerät schon angemeldet: keine Leiste', () => {
    assert.equal(pushBannerMode({ ...base, subscribed: true }), null);
});

test('Weggeklickt: keine Leiste', () => {
    assert.equal(pushBannerMode({ ...base, dismissed: true }), null);
});

test('iPhone im Browser: keine Push-Leiste, in der installierten App schon', () => {
    assert.equal(pushBannerMode({ ...base, ios: true, standalone: false }), null);
    assert.equal(pushBannerMode({ ...base, ios: true, standalone: true }), 'enable');
});

test('Installation ohne Push oder Browser ohne Push: keine Leiste', () => {
    assert.equal(pushBannerMode({ ...base, available: false }), null);
    assert.equal(pushBannerMode({ ...base, supported: false }), null);
});

test('Speicherschlüssel sind eindeutig benannt', () => {
    assert.equal(DISMISS_KEY, 'chormanager.pushBanner.dismissed');
    assert.equal(SYNC_KEY, 'chormanager.pushSync.done');
});

test('Abgleich: einmal je Sitzung und Person', () => {
    assert.equal(needsSync({ subscribed: false, syncedUser: null, currentUser: '7' }), false);
    assert.equal(needsSync({ subscribed: true, syncedUser: null, currentUser: '7' }), true);
    assert.equal(needsSync({ subscribed: true, syncedUser: '7', currentUser: '7' }), false);
});

test('Abgleich: Meldet sich im selben Tab eine andere Person an, wandert das Gerät mit', () => {
    // Sitzung abgelaufen oder OIDC-Logout: Das Logout-Formular lief nie, der
    // Merker der vorigen Person steht noch.
    assert.equal(needsSync({ subscribed: true, syncedUser: '7', currentUser: '9' }), true);
});

test('Hintergrunddienst nicht bereit: der Hinweis nennt, woran es hängt', () => {
    assert.equal(workerProblem(undefined), 'nicht registriert');
    assert.equal(workerProblem({ active: null, installing: {}, waiting: null }), 'wird noch installiert');
    assert.equal(workerProblem({ active: null, installing: null, waiting: {} }), 'wartet auf Aktivierung');
    assert.equal(workerProblem({ active: null, installing: null, waiting: null }), 'ohne aktiven Dienst');
    assert.equal(workerProblem({ active: {}, installing: null, waiting: null }), 'aktiv, antwortet aber nicht');
});

test('Hängt es, nennt der Hinweis den Schritt', () => {
    assert.equal(stallReason('worker', undefined), 'Start des Hintergrunddienstes, nicht registriert');
    assert.equal(stallReason('worker', null), 'Start des Hintergrunddienstes');
    // Dienst läuft, aber Chrome liefert das Abo nicht - auf Android meist die Google-Play-Dienste.
    assert.equal(stallReason('subscription', null), 'Abfrage des Push-Abos');
});
