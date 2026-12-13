// Downloads in der installierten App auf iPhone und iPad.
//
// Vom Home-Bildschirm gestartet hat die App keine Adressleiste und keinen
// Zurück-Knopf. iOS übergeht dort `Content-Disposition: attachment` und zeigt
// die Datei - etwa ein PDF aus dem Probenmaterial - im App-Fenster an: Die Seite
// ist weg, und es gibt keinen Weg zurück. Darum lädt dieses Skript die Datei
// dort selbst und reicht sie an das Teilen-Menü weiter ("In Dateien sichern",
// Bücher, weiterschicken). Die App bleibt dabei, wo sie war.
//
// Im Browser und auf anderen Systemen bleibt der Link ein gewöhnlicher Download.
// `target="_blank"` hilft nicht: iOS öffnet das Ziel dann in Safari außerhalb der
// App, und dort ist niemand angemeldet.
(function (root) {
    // Alle Adressen, die eine Datei als Download ausliefern. Sicherungen
    // (/backups/...) fehlen absichtlich: Das sind Vorgänge für den Desktop.
    const DOWNLOAD_PATH = new RegExp(
        '^/(?:attachments/\\d+/download'
        + '|files/\\d+/download'
        + '|files/versions/\\d+/download'
        + '|files/folders/\\d+/zip'
        + '|s/[A-Za-z0-9_-]{32}/download)$'
    );

    function isDownloadPath(pathname) {
        return DOWNLOAD_PATH.test(pathname);
    }

    function isIos(userAgent, maxTouchPoints) {
        if (/iPhone|iPad|iPod/.test(userAgent)) {
            return true;
        }
        // iPadOS meldet sich als Mac; verraten wird es vom Touchscreen.
        return /Macintosh/.test(userAgent) && maxTouchPoints > 1;
    }

    // Bevorzugt filename* (UTF-8, Umlaute), sonst filename, sonst der Ersatzname.
    function fileNameFromDisposition(header, fallback) {
        const value = header || '';
        const extended = /filename\*\s*=\s*UTF-8''([^;]+)/i.exec(value);
        if (extended) {
            try {
                return decodeURIComponent(extended[1].trim());
            } catch (error) {
                // Kaputte Kodierung: weiter mit dem einfachen Namen.
            }
        }
        const plain = /filename\s*=\s*"([^"]*)"/i.exec(value);
        if (plain && plain[1] !== '') {
            return plain[1];
        }
        return fallback;
    }

    // Nur ein gewöhnlicher Linksklick wird übernommen; mit Zusatztaste oder
    // eigenem Ziel entscheidet weiter der Browser.
    function isPlainClick(event) {
        return event.button === 0
            && !event.defaultPrevented
            && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
    }

    /**
     * Lädt die Datei und öffnet das Teilen-Menü. Ergebnis:
     *  'shared'    - Menü war offen (auch wenn es ohne Auswahl geschlossen wurde)
     *  'needs-tap' - Datei liegt bereit, aber das Antippen ist zu lange her; iOS
     *                verlangt für das Teilen-Menü ein frisches Antippen
     *  'navigate'  - Teilen geht nicht oder der Server liefert keine Datei
     *                (Fehlerseite, Anmeldung): normal hinnavigieren, die Seite hat
     *                dann ihr Menü
     */
    async function fetchAndShare(url, deps) {
        let response;
        try {
            response = await deps.fetch(url, { credentials: 'same-origin' });
        } catch (error) {
            return { outcome: 'navigate' };
        }
        const disposition = response.headers.get('Content-Disposition') || '';
        if (!response.ok || !/^\s*attachment/i.test(disposition)) {
            return { outcome: 'navigate' };
        }

        const blob = await response.blob();
        const name = fileNameFromDisposition(disposition, 'Datei');
        const file = new deps.File([blob], name, { type: blob.type || 'application/octet-stream' });
        if (!deps.canShare({ files: [file] })) {
            return { outcome: 'navigate' };
        }

        return shareFile(file, deps);
    }

    async function shareFile(file, deps) {
        try {
            await deps.share({ files: [file] });
            return { outcome: 'shared' };
        } catch (error) {
            if (error && error.name === 'NotAllowedError') {
                return { outcome: 'needs-tap', file: file };
            }
            // AbortError: Menü ohne Auswahl geschlossen - nichts zu tun.
            return { outcome: 'shared' };
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { isDownloadPath, isIos, fileNameFromDisposition, isPlainClick, fetchAndShare, shareFile };
        return;
    }

    const standalone = (typeof root.matchMedia === 'function' && root.matchMedia('(display-mode: standalone)').matches)
        || root.navigator.standalone === true;
    const nav = root.navigator;
    if (!standalone
        || !isIos(nav.userAgent || '', nav.maxTouchPoints || 0)
        || typeof nav.share !== 'function'
        || typeof nav.canShare !== 'function') {
        return;
    }

    const deps = {
        fetch: root.fetch.bind(root),
        File: root.File,
        canShare: nav.canShare.bind(nav),
        share: nav.share.bind(nav),
    };
    // Bereitliegende Dateien je Link, für das zweite Antippen.
    const prepared = new WeakMap();

    function markReady(link) {
        link.setAttribute('data-app-download-ready', '');
        link.setAttribute('title', 'Datei geladen - nochmals tippen zum Sichern');
        const icon = link.querySelector('.bi-download');
        if (icon) {
            icon.classList.replace('bi-download', 'bi-box-arrow-up');
        }
    }

    function clearReady(link) {
        prepared.delete(link);
        link.removeAttribute('data-app-download-ready');
        link.setAttribute('title', 'Herunterladen');
        const icon = link.querySelector('.bi-box-arrow-up');
        if (icon) {
            icon.classList.replace('bi-box-arrow-up', 'bi-download');
        }
    }

    root.document.addEventListener('click', function (event) {
        const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
        if (!link || !isPlainClick(event)) {
            return;
        }
        const target = link.getAttribute('target');
        if (target && target !== '_self') {
            return;
        }
        const url = new URL(link.href, root.location.href);
        if (url.origin !== root.location.origin || !isDownloadPath(url.pathname)) {
            return;
        }

        event.preventDefault();

        const ready = prepared.get(link);
        if (ready) {
            // Teilen direkt im Klick, damit das Antippen noch frisch ist.
            shareFile(ready, deps).then(function (result) {
                if (result.outcome !== 'needs-tap') {
                    clearReady(link);
                }
            });
            return;
        }

        if (link.getAttribute('aria-busy') === 'true') {
            return;
        }
        link.setAttribute('aria-busy', 'true');
        link.classList.add('disabled');

        fetchAndShare(url.href, deps)
            .then(function (result) {
                if (result.outcome === 'navigate') {
                    root.location.assign(url.href);
                } else if (result.outcome === 'needs-tap') {
                    prepared.set(link, result.file);
                    markReady(link);
                }
            }, function () {
                root.location.assign(url.href);
            })
            .finally(function () {
                link.removeAttribute('aria-busy');
                link.classList.remove('disabled');
            });
    });
})(typeof window !== 'undefined' ? window : globalThis);
