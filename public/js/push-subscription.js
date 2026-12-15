// Push-Benachrichtigungen auf diesem Gerät: Leiste, Profilabschnitt, Abgleich, Logout.
//
// - Leiste "Benachrichtigungen auf dieses Gerät holen" (partials/push_banner.twig): nur,
//   wo Push klappen kann und das Gerät noch nicht angemeldet ist. Am iPhone/iPad gibt es
//   Push nur in der installierten App; im Browser übernimmt die Installationsleiste.
// - Abgleich: Hat der Browser ein Abo, meldet er es einmal je Sitzung beim Server an. So
//   folgt das Abo der Person, die gerade angemeldet ist - auch nach abgelaufener Sitzung.
// - Logout: Das Formular trägt den Endpoint mit (data-push-logout-endpoint), der Server löscht
//   den Eintrag im Logout selbst. Das Browser-Abo bleibt; nach dem nächsten Login meldet der
//   Abgleich das Gerät ohne Klick wieder an.
// - Profil (profile/_push_device.twig): Ein- und Ausschalten für dieses Gerät.
//
// Die Erlaubnis fragt der Browser nur nach einem Klick ab, nie beim Laden der Seite.
(function (root) {
    const DISMISS_KEY = 'chormanager.pushBanner.dismissed';
    const SYNC_KEY = 'chormanager.pushSync.done';
    const STORE_URL = '/profile/push-subscriptions';
    const DELETE_URL = '/profile/push-subscriptions/delete';
    // Wird ausgelöst, wenn sich die Sichtbarkeit der Push-Leiste geklärt hat;
    // install-banner.js richtet sich danach.
    const CHANGE_EVENT = 'chormanager:push-banner-change';
    // So lange darf der Hintergrunddienst brauchen, bis der Kasten einen Hinweis zeigt.
    const READY_TIMEOUT_MS = 8000;

    function pushBannerMode(state) {
        if (!state.available || !state.supported) {
            return null;
        }
        if (state.ios && !state.standalone) {
            return null;
        }
        if (state.permission === 'denied' || state.subscribed || state.dismissed) {
            return null;
        }
        return 'enable';
    }

    // Der öffentliche VAPID-Schlüssel kommt als Base64url; pushManager.subscribe() will Bytes.
    function base64UrlToBytes(value) {
        const padded = value + '='.repeat((4 - (value.length % 4)) % 4);
        const binary = atob(padded.replace(/-/g, '+').replace(/_/g, '/'));
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes;
    }

    // Der Abgleich merkt sich, für wen er lief - nicht nur, dass er lief. Endet
    // eine Sitzung ohne das Logout-Formular (abgelaufen, OIDC-Logout) und meldet
    // sich im selben Tab jemand anderes an, wandert das Gerät so trotzdem mit.
    function needsSync(state) {
        return state.subscribed && state.syncedUser !== state.currentUser;
    }

    // Woran es hängt, wenn der Hintergrunddienst nicht bereit meldet - für den
    // Hinweis im Profil, damit so ein Fall nicht als leerer Kasten endet.
    function workerProblem(registration) {
        if (!registration) {
            return 'nicht registriert';
        }
        if (registration.active) {
            return 'aktiv, antwortet aber nicht';
        }
        if (registration.installing) {
            return 'wird noch installiert';
        }
        if (registration.waiting) {
            return 'wartet auf Aktivierung';
        }
        return 'ohne aktiven Dienst';
    }

    // Der Schritt, an dem es hängt, für den Hinweis im Profil. registration null heißt:
    // noch nicht abgefragt; undefined: abgefragt, keine da.
    function stallReason(stage, registration) {
        if (stage === 'subscription') {
            return 'Abfrage des Push-Abos';
        }
        if (registration === null) {
            return 'Start des Hintergrunddienstes';
        }
        return 'Start des Hintergrunddienstes, ' + workerProblem(registration);
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            DISMISS_KEY: DISMISS_KEY,
            SYNC_KEY: SYNC_KEY,
            CHANGE_EVENT: CHANGE_EVENT,
            pushBannerMode: pushBannerMode,
            needsSync: needsSync,
            workerProblem: workerProblem,
            stallReason: stallReason,
            base64UrlToBytes: base64UrlToBytes,
        };
    }

    if (typeof document === 'undefined') {
        return;
    }

    const banner = document.querySelector('[data-push-banner]');
    if (!banner) {
        return;
    }

    const publicKey = banner.getAttribute('data-push-public-key') || '';
    const currentUser = banner.getAttribute('data-push-user') || '';
    const device = document.querySelector('[data-push-device]');
    const supported = 'serviceWorker' in root.navigator && 'PushManager' in root && 'Notification' in root;
    const ios = /iPhone|iPad|iPod/.test(root.navigator.userAgent || '')
        || (/Macintosh/.test(root.navigator.userAgent || '') && (root.navigator.maxTouchPoints || 0) > 1);

    let currentSubscription = null;

    function storage(kind) {
        try {
            return root[kind];
        } catch (e) {
            return null;
        }
    }

    function readFlag(kind, key) {
        try {
            const store = storage(kind);
            return !!store && store.getItem(key) === '1';
        } catch (e) {
            return false;
        }
    }

    function readSyncedUser() {
        try {
            const store = storage('sessionStorage');
            return store ? store.getItem(SYNC_KEY) : null;
        } catch (e) {
            return null;
        }
    }

    function markSynced() {
        try {
            const store = storage('sessionStorage');
            if (store) {
                store.setItem(SYNC_KEY, currentUser);
            }
        } catch (e) {
            // Ohne Speicher läuft der Abgleich eben bei jedem Seitenaufruf.
        }
    }

    function writeFlag(kind, key, on) {
        try {
            const store = storage(kind);
            if (!store) {
                return;
            }
            if (on) {
                store.setItem(key, '1');
            } else {
                store.removeItem(key);
            }
        } catch (e) {
            // Ohne Speicher gilt der Wunsch nur für diese Seite.
        }
    }

    function isStandalone() {
        const media = typeof root.matchMedia === 'function' && root.matchMedia('(display-mode: standalone)').matches;
        return media || root.navigator.standalone === true;
    }

    function csrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') || '' : '';
    }

    function post(url, subscription) {
        const json = subscription.toJSON();
        const body = new URLSearchParams();
        body.set('endpoint', json.endpoint || '');
        if (json.keys) {
            body.set('p256dh', json.keys.p256dh || '');
            body.set('auth', json.keys.auth || '');
        }
        return root.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrfToken(), Accept: 'application/json' },
            body: body,
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('push request failed: ' + response.status);
            }
            return response.json();
        });
    }

    function permission() {
        return supported ? root.Notification.permission : 'denied';
    }

    function setBannerVisible(visible) {
        banner.hidden = !visible;
        banner.removeAttribute('data-push-banner-pending');
        document.dispatchEvent(new CustomEvent(CHANGE_EVENT));
    }

    function render() {
        const mode = pushBannerMode({
            available: publicKey !== '',
            supported: supported,
            standalone: isStandalone(),
            ios: ios,
            permission: permission(),
            subscribed: currentSubscription !== null,
            dismissed: readFlag('localStorage', DISMISS_KEY),
        });
        setBannerVisible(mode === 'enable');
        renderDevice();
        fillLogoutForms();
    }

    function showHint(name) {
        if (!device) {
            return;
        }
        device.querySelectorAll('[data-push-device-hint]').forEach(function (hint) {
            hint.hidden = hint.getAttribute('data-push-device-hint') !== name;
        });
    }

    function updateDeviceCount(count) {
        const label = device && device.querySelector('[data-push-device-count]');
        if (!label || typeof count !== 'number') {
            return;
        }
        if (count === 0) {
            label.textContent = 'Noch auf keinem Gerät eingeschaltet.';
        } else if (count === 1) {
            label.textContent = 'Auf einem Gerät eingeschaltet.';
        } else {
            label.textContent = 'Auf ' + count + ' Geräten eingeschaltet.';
        }
    }

    function renderDevice() {
        if (!device) {
            return;
        }
        const enable = device.querySelector('[data-push-device-enable]');
        const disable = device.querySelector('[data-push-device-disable]');
        enable.hidden = true;
        disable.hidden = true;

        if (!supported) {
            showHint(ios && !isStandalone() ? 'ios' : 'unsupported');
            return;
        }
        if (ios && !isStandalone()) {
            showHint('ios');
            return;
        }
        if (permission() === 'denied') {
            showHint('denied');
            return;
        }
        showHint(null);
        if (currentSubscription) {
            disable.hidden = false;
        } else {
            enable.hidden = false;
        }
    }

    function enablePush() {
        return root.Notification.requestPermission().then(function (result) {
            if (result !== 'granted') {
                return null;
            }
            return root.navigator.serviceWorker.ready.then(function (registration) {
                return registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: base64UrlToBytes(publicKey),
                });
            }).then(function (subscription) {
                currentSubscription = subscription;
                return post(STORE_URL, subscription).then(function (payload) {
                    markSynced();
                    updateDeviceCount(payload.devices);
                    return subscription;
                });
            });
        });
    }

    function disablePush() {
        const subscription = currentSubscription;
        if (!subscription) {
            return Promise.resolve();
        }
        return post(DELETE_URL, subscription).then(function (payload) {
            updateDeviceCount(payload.devices);
            return subscription.unsubscribe();
        }).then(function () {
            currentSubscription = null;
            writeFlag('sessionStorage', SYNC_KEY, false);
        });
    }

    function onFailure() {
        showHint('error');
    }

    banner.querySelector('[data-push-banner-enable]').addEventListener('click', function () {
        enablePush().then(render, function () {
            render();
            onFailure();
        });
    });

    banner.querySelector('[data-push-banner-dismiss]').addEventListener('click', function () {
        writeFlag('localStorage', DISMISS_KEY, true);
        setBannerVisible(false);
    });

    if (device) {
        device.querySelector('[data-push-device-enable]').addEventListener('click', function () {
            enablePush().then(render, function () {
                render();
                onFailure();
            });
        });
        device.querySelector('[data-push-device-disable]').addEventListener('click', function () {
            disablePush().then(render, function () {
                render();
                onFailure();
            });
        });
    }

    // Logout: Den Endpoint ins Formular legen; gelöscht wird im Logout selbst, solange die
    // Sitzung noch gilt. Ein eigener Aufruf könnte erst nach dem Sitzungsende ankommen.
    function fillLogoutForms() {
        const endpoint = currentSubscription ? currentSubscription.endpoint : '';
        document.querySelectorAll('[data-push-logout-endpoint]').forEach(function (input) {
            input.value = endpoint;
        });
    }

    document.querySelectorAll('form[action="/logout"]').forEach(function (form) {
        form.addEventListener('submit', function () {
            writeFlag('sessionStorage', SYNC_KEY, false);
        });
    });

    if (!supported || publicKey === '') {
        setBannerVisible(false);
        renderDevice();
        return;
    }

    // Solange das Abo nicht gelesen ist, hält die Leiste ihren Platz: install-banner.js
    // zeigt sich in dieser Zeit nicht, damit nie zwei Leisten aufblitzen.
    banner.setAttribute('data-push-banner-pending', '');

    // Meldet der Hintergrunddienst nicht bereit, käme sonst nie eine Antwort: Leiste
    // und Installationsleiste blieben aus, der Profilkasten leer. Nach der Frist gibt
    // die Leiste ihren Platz frei und der Kasten sagt, woran es hängt.
    let stage = 'worker';
    const readyTimer = root.setTimeout(function () {
        setBannerVisible(false);
        const detail = device && device.querySelector('[data-push-device-worker-state]');
        // Erst der Hinweis, dann die Abfrage: Hängt auch sie, bleibt der Kasten
        // sonst wieder leer.
        if (detail) {
            detail.textContent = stallReason(stage, null);
        }
        showHint('worker');
        if (stage === 'worker') {
            root.navigator.serviceWorker.getRegistration().then(function (registration) {
                if (detail && stage === 'worker') {
                    detail.textContent = stallReason('worker', registration);
                }
            }, function () {});
        }
    }, READY_TIMEOUT_MS);

    root.navigator.serviceWorker.ready.then(function (registration) {
        stage = 'subscription';
        return registration.pushManager.getSubscription();
    }).then(function (subscription) {
        root.clearTimeout(readyTimer);
        currentSubscription = subscription;
        if (needsSync({ subscribed: !!subscription, syncedUser: readSyncedUser(), currentUser: currentUser })) {
            post(STORE_URL, subscription).then(function (payload) {
                markSynced();
                updateDeviceCount(payload.devices);
            }).catch(function () {});
        }
        render();
    }).catch(function () {
        root.clearTimeout(readyTimer);
        render();
    });
})(typeof window !== 'undefined' ? window : globalThis);
