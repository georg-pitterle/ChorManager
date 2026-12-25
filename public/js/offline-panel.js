// Der Bereich "Offline verfügbar machen" in jedem Projekt unter "Probenmaterial"
// (templates/partials/downloads_offline_panel.twig). Gespeichert wird über
// offline-store.js; hier stehen nur Text, Knöpfe und Ablauf.
(function (root) {
    const offline = typeof module !== 'undefined' && module.exports
        ? require('./offline-store.js')
        : root.ChorOffline;

    const MANIFEST_URL = '/downloads/offline-manifest';
    const KIND_ORDER = ['sheet', 'audio', 'midi', 'other'];
    const INTERRUPTED = 'Das Laden wurde unterbrochen. Du kannst es fortsetzen.';

    const ACTIONS = {
        none: ['choose'],
        partial: ['resume', 'remove'],
        complete: ['open', 'remove'],
        outdated: ['update', 'open', 'remove'],
    };

    function errorText(state) {
        switch (state.error) {
            case 'aborted':
                return '';
            case 'quota':
                return 'Auf dem Gerät ist zu wenig Platz. '
                    + 'Wähle weniger Dateiarten oder entferne ein anderes Projekt.';
            case 'session':
                return 'Du bist nicht mehr angemeldet. Melde dich neu an und setze das Laden fort.';
            case 'busy':
                return 'Es wird gerade schon etwas geladen. Versuch es gleich noch einmal.';
            case 'files':
                return 'Diese Dateien ließen sich nicht laden: ' + state.failedFiles.join(', ')
                    + '. Alle übrigen sind auf dem Gerät.';
            case 'network':
                return state.status === 'none' ? 'Keine Verbindung. Versuch es später noch einmal.' : INTERRUPTED;
            default:
                return 'Das hat nicht geklappt. Versuch es später noch einmal.';
        }
    }

    function labelFor(state) {
        switch (state.status) {
            case 'partial':
                return 'Nicht vollständig geladen';
            case 'complete':
                return 'Offline · ' + offline.formatBytes(state.bytes);
            case 'outdated':
                return state.newFiles === 1 ? '1 Datei geändert' : state.newFiles + ' Dateien geändert';
            default:
                return '';
        }
    }

    function panelView(state) {
        if (state.loading) {
            return {
                label: state.loading.done + ' von ' + state.loading.total + ' Dateien',
                actions: ['cancel'],
                message: 'Lass diese Seite offen, bis alles geladen ist.',
            };
        }

        let message = '';
        if (state.error) {
            message = errorText(state);
        } else if (state.iosTab && state.status === 'none') {
            // Safari und die App vom Home-Bildschirm haben getrennte Speicher.
            message = 'Öffne zuerst die installierte App. Was du hier speicherst, ist dort nicht verfügbar.';
        }

        return { label: labelFor(state), actions: ACTIONS[state.status], message: message };
    }

    // `state` nur beim Aktualisieren: Dann gilt die frühere Auswahl, und Neues kommt dazu.
    function choicesFor(project, state) {
        const sizes = offline.sizesByKind(project);
        const labels = {};
        project.songs.forEach(function (song) {
            song.groups.forEach(function (group) {
                labels[group.kind] = group.label;
            });
        });

        function isChecked(kind) {
            return Boolean(state && state.kinds.includes(kind))
                || (kind !== 'other' && (!state || state.newKinds.includes(kind)));
        }

        return KIND_ORDER.filter(function (kind) {
            return kind in sizes;
        }).map(function (kind) {
            return { kind: kind, label: labels[kind], size: sizes[kind], checked: isChecked(kind) };
        });
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { choicesFor: choicesFor, panelView: panelView };
    }

    if (typeof document === 'undefined') {
        return;
    }

    const store = offline.openOfflineStore();
    const sections = Array.from(document.querySelectorAll('[data-offline-panel]'));
    if (!store || sections.length === 0) {
        return;
    }

    async function fetchManifest() {
        let response;
        try {
            response = await root.fetch(MANIFEST_URL, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
        } catch (error) {
            throw new offline.OfflineError('network');
        }
        if (response.redirected || response.status === 401) {
            throw new offline.OfflineError('session');
        }
        if (!response.ok) {
            throw new offline.OfflineError('network');
        }

        return response.json();
    }

    function isIosTab() {
        const standalone = root.navigator.standalone === true
            || root.matchMedia('(display-mode: standalone)').matches;

        return !standalone && Boolean(root.ChorInstallBanner)
            && root.ChorInstallBanner.isIos(root.navigator.userAgent || '', root.navigator.maxTouchPoints || 0);
    }

    function createPanel(section) {
        const projectId = Number(section.dataset.projectId);
        const label = section.querySelector('[data-offline-label]');
        const message = section.querySelector('[data-offline-message]');
        const progress = section.querySelector('[data-offline-progress]');
        const bar = progress.querySelector('.progress-bar');
        const choice = section.querySelector('[data-offline-choice]');
        const options = section.querySelector('[data-offline-options]');
        const confirm = section.querySelector('[data-offline-confirm]');
        const buttons = Array.from(section.querySelectorAll('[data-offline-action]'));
        let state = { status: 'none', newFiles: 0, newKinds: [], bytes: 0, kinds: [], iosTab: isIosTab() };
        let controller = null;

        function render() {
            const view = panelView(state);
            const focused = document.activeElement;
            const hadFocus = focused !== document.body && section.contains(focused);

            // Der Zähler springt mit jeder Datei; vorgelesen werden nur Beginn, Ende und Fehler.
            label.setAttribute('aria-live', state.loading ? 'off' : 'polite');
            label.textContent = view.label;
            // Nur bei neuem Text, sonst läse ein Screenreader ihn je Datei noch einmal vor.
            if (message.textContent !== view.message) {
                message.textContent = view.message;
            }
            message.hidden = view.message === '';
            buttons.forEach(function (button) {
                button.hidden = !view.actions.includes(button.dataset.offlineAction);
            });
            progress.hidden = !state.loading;
            if (state.loading) {
                const percent = state.loading.total === 0
                    ? 0
                    : Math.round((state.loading.done / state.loading.total) * 100);
                bar.style.setProperty('--progress-value', percent + '%');
                progress.setAttribute('aria-valuenow', String(percent));
            }

            // Verschwindet der gedrückte Knopf, stünde die Tastatur sonst am Seitenanfang.
            if (hadFocus && focused.closest('[hidden]')) {
                const next = buttons.find(function (button) {
                    return !button.hidden;
                });
                if (next) {
                    next.focus();
                }
            }
        }

        async function refresh(extra) {
            state = Object.assign({ iosTab: state.iosTab }, await store.projectState(projectId), extra);
            render();
        }

        function closeChoice() {
            choice.hidden = true;
            buttons.forEach(function (button) {
                if (button.hasAttribute('aria-expanded')) {
                    button.setAttribute('aria-expanded', 'false');
                }
            });
        }

        // `offered`: was dabei zur Wahl stand; fehlt beim bloßen Fortsetzen.
        async function save(kinds, offered) {
            controller = new AbortController();
            state = Object.assign({}, state, { error: null, loading: { done: 0, total: 0 } });
            closeChoice();
            render();
            let error = null;
            let failedFiles = [];
            try {
                // Bittet den Browser, das Gespeicherte nicht von selbst wegzuräumen. Lehnt
                // er ab, wird trotzdem gespeichert.
                if (root.navigator.storage && root.navigator.storage.persist) {
                    await root.navigator.storage.persist().catch(function () {});
                }
                await store.saveProject({
                    manifest: await fetchManifest(),
                    projectId: projectId,
                    kinds: kinds,
                    offered: offered,
                    signal: controller.signal,
                    onProgress: function (step) {
                        state.loading = step;
                        render();
                    },
                });
            } catch (failure) {
                error = failure.code || 'unknown';
                failedFiles = failure.files || [];
            }
            controller = null;
            await refresh({ error: error, failedFiles: failedFiles });
        }

        function renderChoices(project) {
            options.replaceChildren.apply(options, choicesFor(project, state.status === 'none' ? null : state).map(function (entry) {
                const row = document.createElement('div');
                row.className = 'form-check offline-panel__option';
                const input = document.createElement('input');
                input.type = 'checkbox';
                input.className = 'form-check-input';
                input.id = 'offline-' + projectId + '-' + entry.kind;
                input.value = entry.kind;
                input.checked = entry.checked;
                const text = document.createElement('label');
                text.className = 'form-check-label';
                text.htmlFor = input.id;
                const size = document.createElement('span');
                size.className = 'offline-panel__size';
                size.textContent = offline.formatBytes(entry.size);
                text.append(entry.label, ' ', size);
                row.append(input, text);

                return row;
            }));
            updateConfirm();
        }

        function kindsIn(selector) {
            return Array.from(options.querySelectorAll(selector)).map(function (input) {
                return input.value;
            });
        }

        function updateConfirm() {
            confirm.disabled = kindsIn('input:checked').length === 0;
        }

        async function choose(button) {
            if (!choice.hidden) {
                closeChoice();
                return;
            }
            button.disabled = true;
            try {
                const manifest = await fetchManifest();
                const project = manifest.projects.find(function (candidate) {
                    return candidate.id === projectId;
                });
                if (!project) {
                    throw new offline.OfflineError('network');
                }
                state.error = null;
                renderChoices(project);
                choice.hidden = false;
                button.setAttribute('aria-expanded', 'true');
            } catch (failure) {
                state.error = failure.code || 'unknown';
            }
            button.disabled = false;
            render();
        }

        const handlers = {
            choose: choose,
            resume: function () {
                return save(state.kinds);
            },
            update: function (button) {
                // Eine neue Dateiart kann groß sein: erst mit Größe zeigen, dann laden.
                return state.newKinds.length > 0 ? choose(button) : save(state.kinds);
            },
            cancel: function () {
                controller.abort();
            },
            remove: async function () {
                try {
                    await store.removeProject(projectId);
                    await refresh();
                } catch (failure) {
                    state.error = failure.code || 'unknown';
                    render();
                }
            },
        };

        buttons.forEach(function (button) {
            const handler = handlers[button.dataset.offlineAction];
            if (handler) {
                button.addEventListener('click', function () {
                    handler(button);
                });
            }
        });
        options.addEventListener('change', updateConfirm);
        confirm.addEventListener('click', function () {
            save(kindsIn('input:checked'), kindsIn('input'));
        });

        return { refresh: refresh, isLoading: () => controller !== null, reveal: () => { section.hidden = false; } };
    }

    const panels = sections.map(createPanel);

    function refreshAll() {
        return Promise.all(panels.filter(function (panel) {
            return !panel.isLoading();
        }).map(function (panel) {
            return panel.refresh();
        }));
    }

    async function start() {
        await store.verify();
        await refreshAll();
        panels.forEach(function (panel) {
            panel.reveal();
        });

        // Ohne Gespeichertes bleibt es bei der Anzeige - kein Abruf auf Vorrat.
        if (await store.readIndex() === null) {
            return;
        }
        const manifest = await fetchManifest();
        await store.sync(manifest);
        await refreshAll();
        await store.refreshShell(manifest.shell);
    }

    start().catch(function () {
        // Kein Netz oder kein Speicherzugriff: Die Anzeige bleibt, wie sie ist. Beim
        // nächsten Aufruf der Seite wird wieder abgeglichen.
    });
})(typeof self !== 'undefined' ? self : globalThis);
