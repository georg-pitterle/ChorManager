// "Offline üben": räumt Gespeichertes weg, das nicht mehr auf dieses Gerät gehört.
//
// Zwei Anlässe:
// - Abgemeldet: Der Server setzt nach einer echten Abmeldung das Cookie offline_purge
//   (App\Util\OfflinePurgeSignal). Die nächste eigene Seite löscht dann alles.
// - Jemand anderer meldet sich an: Die Kennung im <body> von layout.twig passt nicht
//   zu der im Verzeichnis.
//
// Eine bloß abgelaufene Sitzung löscht nichts, sonst wäre das Material gerade unterwegs
// weg. Wer aber selbst "Abmelden" drückt, während sie abgelaufen ist, erreicht die
// Abmeldung am Server nicht mehr (CsrfMiddleware) - dafür setzt das eigene Formular das
// Signal schon beim Absenden. Eine fremde Seite kann das nicht auslösen. offline-page.js wartet auf ChorOfflineSession.ready, bevor es etwas anzeigt.
(function (root) {
    const SIGNAL = /(?:^|;\s*)offline_purge=1(?:;|$)/;

    const SIGN_OUT_ACTIONS = ['/logout', '/oidc/logout'];

    function signalSignOut(form, page) {
        if (SIGN_OUT_ACTIONS.includes(form.getAttribute('action'))) {
            page.cookie = 'offline_purge=1; Max-Age=31536000; Path=/; SameSite=Lax';
        }
    }

    async function purgeForeignData(options) {
        const signedOut = SIGNAL.test(options.page.cookie);
        const userId = Number(options.userId) || 0;

        if (options.caches && (signedOut || userId) && await options.caches.has('chor-offline-index')) {
            const store = options.openStore();
            if (store && signedOut) {
                await store.purge();
            } else if (store) {
                await store.purgeIfForeign(userId);
            }
        }

        // Erst nach dem Löschen: Bricht es ab, versucht es die nächste Seite wieder.
        if (signedOut) {
            options.page.cookie = 'offline_purge=; Max-Age=0; Path=/; SameSite=Lax';
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { purgeForeignData: purgeForeignData, signalSignOut: signalSignOut };
    }

    if (typeof document === 'undefined') {
        return;
    }

    document.addEventListener('submit', function (event) {
        signalSignOut(event.target, document);
    });

    root.ChorOfflineSession = {
        ready: purgeForeignData({
            userId: document.body.dataset.userId,
            page: document,
            caches: root.caches,
            openStore: root.ChorOffline.openOfflineStore,
        }).catch(function () {
            // Kein Zugriff auf den Speicher: Dann liegt dort auch nichts.
        }),
    };
})(typeof self !== 'undefined' ? self : globalThis);
