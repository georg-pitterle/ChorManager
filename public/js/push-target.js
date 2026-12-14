// Wohin ein Klick auf eine Push-Nachricht führt.
//
// Der Link stammt aus der Nutzlast, die der eigene Server geschickt hat. Der Service
// Worker öffnet ihn trotzdem nur, wenn er auf dieselbe Origin zeigt; alles andere
// - fremde Adresse, kaputter oder fehlender Link - führt auf die Startseite.
// Geladen vom Service Worker (importScripts) und von den Tests (require).
(function (root) {
    function resolvePushTarget(url, origin) {
        var fallback = origin + '/';
        if (typeof url !== 'string' || url === '') {
            return fallback;
        }

        var target;
        try {
            target = new URL(url, origin);
        } catch (e) {
            return fallback;
        }

        return target.origin === origin ? target.href : fallback;
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { resolvePushTarget: resolvePushTarget };
    }

    root.resolvePushTarget = resolvePushTarget;
})(typeof self !== 'undefined' ? self : globalThis);
