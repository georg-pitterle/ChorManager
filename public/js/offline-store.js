// Gerätespeicher von "Offline üben": welche Projekte auf dem Gerät liegen und ihre Dateien.
//
// Geladen von der Probenmaterial-Seite, der Offline-Seite, dem Service Worker
// (importScripts) und den Tests (require). Geschrieben und gelöscht wird nur von einer
// Seite aus; der Service Worker liest.
//
// Drei Arten von Cache-Speicher, alle mit demselben Vorspann:
// - chor-offline-index: ein Eintrag mit dem Verzeichnis
//   {userId, shellVersion, projects: {[id]: {id, name, position, newFiles, newKinds, active, pending}}}
// - chor-offline-files: die Dateien unter /attachments/{id}
// - chor-offline-shell-<version>: Offline-Seite, Styles, Skripte, pdf.js
//
// `active` ist der nutzbare Stand eines Projekts, `pending` einer, der noch lädt oder
// abgebrochen wurde; beide sind {kinds, offered, songs}: gewählte und damals angebotene
// Dateiarten. Erst nach der letzten Datei wird aus `pending` `active`. Ein halb geladenes
// Projekt kann so nie als vollständig gelten.
(function (root) {
    const PREFIX = 'chor-offline-';
    const INDEX_CACHE = PREFIX + 'index';
    const FILE_CACHE = PREFIX + 'files';
    const SHELL_PREFIX = PREFIX + 'shell-';
    const INDEX_KEY = '/offline-index.json';
    const SAVE_LOCK = 'chor-offline-save';
    const INDEX_LOCK = 'chor-offline-index';
    const SHELL_BATCH = 6;
    const ATTACHMENT_PATH = /^\/attachments\/(\d+)\/(preview|download)$/;
    const SHELL_PATH = /^\/(?:(?:css|js|vendor|icons)\/.+|theme\.css|manifest\.webmanifest|favicon\.ico)$/;

    // Codes: quota, network, session, aborted, busy, files (mit den Namen in `files`);
    // intern missing und size für eine einzelne unbrauchbare Datei.
    class OfflineError extends Error {
        constructor(code, files) {
            super('Offline-Speicher: ' + code);
            this.name = 'OfflineError';
            this.code = code;
            this.files = files || [];
        }
    }

    // null: keine brauchbare Angabe, also die ganze Datei. Mehrere Bereiche auf einmal
    // fordert kein Abspieler an; auch dann kommt die ganze Datei.
    function parseRange(header, size) {
        const match = /^bytes=(\d*)-(\d*)$/.exec(header || '');
        if (!match || (match[1] === '' && match[2] === '')) {
            return null;
        }

        if (match[1] === '') {
            const suffix = Number(match[2]);
            return suffix === 0 || size === 0
                ? 'unsatisfiable'
                : { start: Math.max(0, size - suffix), end: size - 1 };
        }

        const start = Number(match[1]);
        const end = match[2] === '' ? size - 1 : Math.min(Number(match[2]), size - 1);
        if (match[2] !== '' && Number(match[2]) < start) {
            return null;
        }

        return start >= size ? 'unsatisfiable' : { start: start, end: end };
    }

    function filesOf(songs) {
        const files = new Map();
        songs.forEach(function (song) {
            song.groups.forEach(function (group) {
                group.files.forEach(function (file) {
                    files.set(file.id, file);
                });
            });
        });

        return Array.from(files.values());
    }

    function bytesOf(files) {
        return files.reduce(function (sum, file) {
            return sum + file.size;
        }, 0);
    }

    // Behält nur Dateien, für die `keep` zutrifft; leere Gruppen und Lieder fallen weg.
    function pickSongs(songs, keep) {
        return songs.map(function (song) {
            const groups = song.groups.map(function (group) {
                return Object.assign({}, group, {
                    files: group.files.filter(function (file) {
                        return keep(file, group);
                    }),
                });
            }).filter(function (group) {
                return group.files.length > 0;
            });

            return Object.assign({}, song, { groups: groups });
        }).filter(function (song) {
            return song.groups.length > 0;
        });
    }

    function songsOfKinds(project, kinds) {
        return pickSongs(project.songs, function (file, group) {
            return kinds.includes(group.kind);
        });
    }

    function sizesByKind(project) {
        const sizes = {};
        project.songs.forEach(function (song) {
            song.groups.forEach(function (group) {
                sizes[group.kind] = 0;
            });
        });
        Object.keys(sizes).forEach(function (kind) {
            sizes[kind] = bytesOf(filesOf(songsOfKinds(project, [kind])));
        });

        return sizes;
    }

    // Vergleicht den nutzbaren Stand mit der Dateiliste des Servers. Weggefallene Dateien
    // bleiben bis zum Aktualisieren: Ein ersetztes Notenblatt wäre sonst schon weg, bevor
    // das neue geladen ist.
    function noteChanges(entry, project) {
        const active = entry.active;
        const current = songsOfKinds(project, active.kinds);
        const idsOf = function (songs) {
            return new Set(filesOf(songs).map(function (file) {
                return file.id;
            }));
        };
        const known = idsOf(active.songs);
        const listed = idsOf(current);
        const added = Array.from(listed).filter(function (id) {
            return !known.has(id);
        }).length;
        const gone = Array.from(known).filter(function (id) {
            return !listed.has(id);
        }).length;

        entry.newKinds = Object.keys(sizesByKind(project)).filter(function (kind) {
            return !active.offered.includes(kind);
        });
        // Eine ersetzte Datei ist eine neue und eine weggefallene, zählt aber einmal.
        entry.newFiles = Math.max(added, gone) + filesOf(songsOfKinds(project, entry.newKinds)).length;
        if (gone === 0) {
            // Übernimmt geänderte Titel und Bezeichnungen.
            active.songs = pickSongs(current, function (file) {
                return known.has(file.id);
            });
        }
    }

    // Wie App\Util\ByteFormatter: KB ganzzahlig, ab MB eine Nachkommastelle.
    function formatBytes(bytes) {
        if (bytes < 1024) {
            return bytes + ' B';
        }
        if (bytes < 1048576) {
            return Math.round(bytes / 1024) + ' KB';
        }
        const inGigabytes = bytes >= 1073741824;
        const value = bytes / (inGigabytes ? 1073741824 : 1048576);

        return value.toFixed(1).replace('.', ',') + (inGigabytes ? ' GB' : ' MB');
    }

    function fileKey(id) {
        return '/attachments/' + id;
    }

    function asOfflineError(error, fallback) {
        if (error instanceof OfflineError) {
            return error;
        }
        if (error && error.name === 'QuotaExceededError') {
            return new OfflineError('quota');
        }
        if (error && error.name === 'AbortError') {
            return new OfflineError('aborted');
        }

        return fallback ? new OfflineError(fallback) : error;
    }

    function createOfflineStore(dependencies) {
        const caches = dependencies.caches;
        const fetch = dependencies.fetch;
        const storage = dependencies.storage;
        const locks = dependencies.locks;
        let saving = false;
        let queue = Promise.resolve();

        // Kurzes Schloss um "prüfen und schreiben". Ohne es könnte eine Abmeldung genau
        // zwischen Prüfung und Schreiben löschen, und danach läge doch wieder etwas da.
        function exclusive(work) {
            if (locks) {
                return locks.request(INDEX_LOCK, work);
            }
            const run = queue.then(work);
            queue = run.catch(function () {});

            return run;
        }

        // Ein Ladelauf zur Zeit, über alle Tabs hinweg.
        async function whileSaving(work) {
            if (saving) {
                throw new OfflineError('busy');
            }
            saving = true;
            try {
                if (!locks) {
                    return await work();
                }

                return await locks.request(SAVE_LOCK, { ifAvailable: true }, function (lock) {
                    if (!lock) {
                        throw new OfflineError('busy');
                    }

                    return work();
                });
            } finally {
                saving = false;
            }
        }

        // Öffnen legt einen Speicher an. Beim Lesen soll das nicht passieren.
        async function openExisting(name) {
            return await caches.has(name) ? caches.open(name) : null;
        }

        async function readIndex() {
            const cache = await openExisting(INDEX_CACHE);
            const response = cache ? await cache.match(INDEX_KEY) : undefined;
            if (!response) {
                return null;
            }
            try {
                return await response.json();
            } catch (error) {
                return null;
            }
        }

        async function writeIndex(index) {
            const cache = await caches.open(INDEX_CACHE);
            await cache.put(INDEX_KEY, new Response(JSON.stringify(index), {
                headers: { 'Content-Type': 'application/json' },
            }));
        }

        async function deleteAll() {
            const names = await caches.keys();
            await Promise.all(names.filter(function (name) {
                return name.startsWith(PREFIX);
            }).map(function (name) {
                return caches.delete(name);
            }));
        }

        function purge() {
            return exclusive(deleteAll);
        }

        function purgeIfForeign(userId) {
            return exclusive(async function () {
                const index = await readIndex();
                if (index === null || index.userId !== userId) {
                    await deleteAll();
                }
            });
        }

        // Schreiben eines Ladelaufs: nur, solange das Verzeichnis noch derselben Person
        // gehört. Wer sich inzwischen abgemeldet hat, will nichts mehr auf dem Gerät haben.
        function whileOwned(userId, work) {
            return exclusive(async function () {
                const index = await readIndex();
                if (index === null) {
                    await deleteAll();
                    throw new OfflineError('aborted');
                }
                if (index.userId !== userId) {
                    throw new OfflineError('aborted');
                }

                return work(index);
            });
        }

        async function savedFileIds() {
            const cache = await openExisting(FILE_CACHE);
            const keys = cache ? await cache.keys() : [];

            return new Set(keys.map(function (request) {
                return Number(new URL(request.url).pathname.split('/').pop());
            }));
        }

        // Löscht Dateien, die kein Projekt mehr nennt. Dateien liegen nur einmal da, auch
        // wenn mehrere Projekte dasselbe Lied haben.
        async function dropUnusedFiles(index) {
            const used = new Set();
            Object.values(index.projects).forEach(function (entry) {
                [entry.active, entry.pending].forEach(function (part) {
                    if (part) {
                        filesOf(part.songs).forEach(function (file) {
                            used.add(file.id);
                        });
                    }
                });
            });

            const cache = await openExisting(FILE_CACHE);
            for (const id of await savedFileIds()) {
                if (!used.has(id)) {
                    await cache.delete(fileKey(id));
                }
            }
        }

        async function assertSpace(files) {
            if (!storage || typeof storage.estimate !== 'function') {
                return;
            }
            let estimate;
            try {
                estimate = await storage.estimate();
            } catch (error) {
                return;
            }
            if (estimate && estimate.quota && bytesOf(files) > estimate.quota - (estimate.usage || 0)) {
                throw new OfflineError('quota');
            }
        }

        async function request(url, options) {
            let response;
            try {
                response = await fetch(url, Object.assign({ credentials: 'same-origin', cache: 'no-store' }, options));
            } catch (error) {
                throw asOfflineError(error, 'network');
            }
            // Eine abgelaufene Sitzung leitet auf die Anmeldung um, und die antwortet mit
            // 200. Ohne diese Prüfung läge die Anmeldeseite als Notenblatt im Speicher.
            if (response.redirected || response.status === 401) {
                throw new OfflineError('session');
            }
            if (!response.ok) {
                throw new OfflineError(response.status === 404 ? 'missing' : 'network');
            }

            return response;
        }

        async function loadFile(file, signal) {
            const action = file.previewable ? 'preview' : 'download';
            const response = await request(fileKey(file.id) + '/' + action, { signal: signal });
            let blob;
            try {
                blob = await response.blob();
            } catch (error) {
                throw asOfflineError(error, 'network');
            }
            if (blob.size !== file.size) {
                throw new OfflineError('size');
            }

            return new Response(blob, {
                headers: {
                    'Content-Type': file.mime,
                    'X-Offline-Name': encodeURIComponent(file.name),
                    'X-Offline-Inline': file.previewable ? '1' : '0',
                },
            });
        }

        async function loadShell(shell, userId, signal) {
            const name = SHELL_PREFIX + shell.version;
            const index = await readIndex();
            if (index !== null && index.shellVersion === shell.version && await caches.has(name)) {
                return;
            }

            try {
                const cache = await caches.open(name);
                for (let at = 0; at < shell.urls.length; at += SHELL_BATCH) {
                    await Promise.all(shell.urls.slice(at, at + SHELL_BATCH).map(async function (url) {
                        const response = await request(url, {
                            signal: signal,
                            // Damit zählt der Abruf der Seite nicht als Seitenaufruf.
                            headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        });
                        await cache.put(url, response);
                    }));
                }
                await whileOwned(userId, async function (current) {
                    current.shellVersion = shell.version;
                    await writeIndex(current);
                    for (const other of await caches.keys()) {
                        if (other.startsWith(SHELL_PREFIX) && other !== name) {
                            await caches.delete(other);
                        }
                    }
                });
            } catch (error) {
                await caches.delete(name);
                throw asOfflineError(error);
            }
        }

        function saveProject(options) {
            const manifest = options.manifest;
            const userId = manifest.user_id;
            const signal = options.signal;
            const onProgress = options.onProgress || function () {};

            return whileSaving(async function () {
                const project = manifest.projects.find(function (candidate) {
                    return candidate.id === options.projectId;
                });
                if (!project) {
                    throw new OfflineError('network');
                }

                const songs = songsOfKinds(project, options.kinds);
                const files = filesOf(songs);
                const saved = await savedFileIds();
                await assertSpace(files.filter(function (file) {
                    return !saved.has(file.id);
                }));

                try {
                    await exclusive(async function () {
                        let index = await readIndex();
                        if (index === null || index.userId !== userId) {
                            await deleteAll();
                            index = { userId: userId, shellVersion: null, projects: {} };
                        }
                        const entry = index.projects[project.id]
                            || { id: project.id, newFiles: 0, newKinds: [], active: null, pending: null };
                        const previous = entry.pending || entry.active;
                        entry.name = project.name;
                        entry.position = manifest.projects.indexOf(project);
                        entry.pending = {
                            kinds: options.kinds,
                            // Ohne neue Auswahl gilt weiter, was damals zur Wahl stand. Sonst
                            // bliebe eine inzwischen neue Dateiart für immer unerwähnt.
                            offered: options.offered
                                || (previous ? previous.offered : Object.keys(sizesByKind(project))),
                            songs: songs,
                        };
                        index.projects[project.id] = entry;
                        await writeIndex(index);
                    });

                    const failed = [];
                    let done = 0;
                    onProgress({ done: done, total: files.length });
                    await loadShell(manifest.shell, userId, signal);

                    for (const file of files) {
                        if (signal && signal.aborted) {
                            throw new OfflineError('aborted');
                        }
                        // Nach dem Anlegen neu gelesen: Dabei können fremde Dateien gelöscht
                        // worden sein, die vorher noch dalagen.
                        if (!(await savedFileIds()).has(file.id)) {
                            let response;
                            try {
                                response = await loadFile(file, signal);
                            } catch (error) {
                                if (error.code !== 'missing' && error.code !== 'size') {
                                    throw error;
                                }
                                // Liegt an dieser einen Datei: Die übrigen sollen trotzdem mit.
                                failed.push(file.name);
                                continue;
                            }
                            await whileOwned(userId, async function () {
                                const cache = await caches.open(FILE_CACHE);
                                await cache.put(fileKey(file.id), response);
                            });
                        }
                        done += 1;
                        onProgress({ done: done, total: files.length });
                    }

                    if (failed.length > 0) {
                        throw new OfflineError('files', failed);
                    }

                    await whileOwned(userId, async function (index) {
                        const entry = index.projects[project.id];
                        if (!entry || !entry.pending) {
                            // In einem anderen Tab entfernt, während hier geladen wurde.
                            await dropUnusedFiles(index);
                            throw new OfflineError('aborted');
                        }
                        entry.active = entry.pending;
                        entry.pending = null;
                        noteChanges(entry, project);
                        await writeIndex(index);
                        await dropUnusedFiles(index);
                    });
                } catch (error) {
                    throw asOfflineError(error);
                }
            });
        }

        function removeProject(projectId) {
            return exclusive(async function () {
                const index = await readIndex();
                if (index === null) {
                    return;
                }
                delete index.projects[projectId];
                if (Object.keys(index.projects).length === 0) {
                    await deleteAll();
                    return;
                }
                await writeIndex(index);
                await dropUnusedFiles(index);
            });
        }

        // Gleicht das Gerät mit der Dateiliste des Servers ab. Projekte, in denen die Person
        // nicht mehr mitsingt, verschwinden sofort; Änderungen an Dateien werden nur gemeldet.
        // `pending` bleibt unberührt: Womöglich lädt ein anderer Tab gerade genau diese Liste.
        async function sync(manifest) {
            if (await readIndex() === null) {
                return;
            }
            await purgeIfForeign(manifest.user_id);

            await exclusive(async function () {
                const index = await readIndex();
                if (index === null) {
                    return;
                }

                const projects = {};
                manifest.projects.forEach(function (project, position) {
                    const entry = index.projects[project.id];
                    if (!entry || filesOf(project.songs).length === 0) {
                        return;
                    }
                    entry.name = project.name;
                    entry.position = position;
                    if (entry.active) {
                        noteChanges(entry, project);
                    }
                    projects[project.id] = entry;
                });
                index.projects = projects;

                if (Object.keys(projects).length === 0) {
                    await deleteAll();
                    return;
                }
                await writeIndex(index);
                await dropUnusedFiles(index);
            });
        }

        // iOS räumt bei Platzmangel auf, ohne zu fragen. Fehlt eine Datei, ist das Projekt
        // unvollständig und lässt sich fortsetzen.
        function verify() {
            return exclusive(async function () {
                const index = await readIndex();
                if (index === null) {
                    return;
                }
                const saved = await savedFileIds();
                let changed = false;
                Object.values(index.projects).forEach(function (entry) {
                    const intact = !entry.active || filesOf(entry.active.songs).every(function (file) {
                        return saved.has(file.id);
                    });
                    if (!intact) {
                        entry.pending = entry.pending || entry.active;
                        entry.active = null;
                        entry.newFiles = 0;
                        entry.newKinds = [];
                        changed = true;
                    }
                });
                if (changed) {
                    await writeIndex(index);
                }
            });
        }

        async function projectState(projectId) {
            const index = await readIndex();
            const entry = index ? index.projects[projectId] : undefined;
            if (!entry) {
                return { status: 'none', newFiles: 0, newKinds: [], bytes: 0, kinds: [] };
            }
            const part = entry.active || entry.pending;
            const status = !entry.active ? 'partial' : (entry.newFiles > 0 ? 'outdated' : 'complete');

            return {
                status: status,
                newFiles: entry.newFiles,
                newKinds: entry.newKinds,
                bytes: bytesOf(filesOf(part.songs)),
                kinds: part.kinds,
            };
        }

        async function refreshShell(shell) {
            const index = await readIndex();
            if (index === null) {
                return;
            }
            await whileSaving(function () {
                return loadShell(shell, index.userId);
            });
        }

        async function shellResponse(url) {
            const index = await readIndex();
            const cache = index && index.shellVersion
                ? await openExisting(SHELL_PREFIX + index.shellVersion)
                : null;
            const response = cache ? await cache.match(url, { ignoreVary: true }) : undefined;

            return response || null;
        }

        // Antwort des Service Workers für einen gespeicherten Anhang. Was online nicht im
        // Browser angezeigt wird (AttachmentPreview::isInlineServable), wird es auch hier
        // nicht: Eine HTML-Datei liefe sonst als Seite der eigenen Herkunft.
        async function responseFor(attachmentId, action, rangeHeader) {
            const cache = await openExisting(FILE_CACHE);
            const saved = cache ? await cache.match(fileKey(attachmentId)) : undefined;
            if (!saved) {
                return null;
            }

            const blob = await saved.blob();
            const headers = {
                'Content-Type': saved.headers.get('Content-Type'),
                'Content-Length': String(blob.size),
                'X-Content-Type-Options': 'nosniff',
                'Cache-Control': 'no-store',
            };

            if (action !== 'preview' || saved.headers.get('X-Offline-Inline') !== '1') {
                headers['Content-Disposition'] = "attachment; filename*=UTF-8''" + saved.headers.get('X-Offline-Name');
                return new Response(blob, { headers: headers });
            }

            headers['Accept-Ranges'] = 'bytes';
            const range = parseRange(rangeHeader, blob.size);
            if (range === null) {
                return new Response(blob, { headers: headers });
            }
            if (range === 'unsatisfiable') {
                return new Response(null, {
                    status: 416,
                    headers: { 'Content-Range': 'bytes */' + blob.size },
                });
            }

            headers['Content-Range'] = 'bytes ' + range.start + '-' + range.end + '/' + blob.size;
            headers['Content-Length'] = String(range.end - range.start + 1);

            return new Response(blob.slice(range.start, range.end + 1, headers['Content-Type']), {
                status: 206,
                headers: headers,
            });
        }

        return {
            readIndex: readIndex,
            savedFileIds: savedFileIds,
            saveProject: saveProject,
            removeProject: removeProject,
            sync: sync,
            verify: verify,
            projectState: projectState,
            refreshShell: refreshShell,
            shellResponse: shellResponse,
            responseFor: responseFor,
            purge: purge,
            purgeIfForeign: purgeIfForeign,
        };
    }

    // Was der Service Worker mit einer Anfrage tut (public/sw.js). Nur nach Adresse und
    // Art entschieden, weil er sofort sagen muss, ob er antwortet.
    //
    // Die Abmeldung steht bewusst nicht dabei: Ein Formular an /logout kann auch eine
    // fremde Seite abschicken. Gelöscht wird erst auf das Signal des Servers
    // (offline-session.js).
    function classifyRequest(request) {
        const url = new URL(request.url);
        if (url.origin !== request.origin || request.method !== 'GET') {
            return 'ignore';
        }
        if (ATTACHMENT_PATH.test(url.pathname)) {
            return 'attachment';
        }
        if (request.mode === 'navigate') {
            return url.pathname === '/offline' ? 'offline-page' : 'navigation';
        }

        return SHELL_PATH.test(url.pathname) ? 'shell' : 'ignore';
    }

    // Der Speicher mit den Schnittstellen des Browsers - oder null, wo sie fehlen (alte
    // Browser, Aufruf ohne https).
    function openOfflineStore() {
        // Im Service Worker selbst gibt es `registration`, auf der Seite `navigator.serviceWorker`.
        const hasServiceWorker = root.registration || (root.navigator && root.navigator.serviceWorker);
        if (!root.caches || !hasServiceWorker) {
            return null;
        }

        return createOfflineStore({
            caches: root.caches,
            fetch: root.fetch.bind(root),
            storage: root.navigator.storage,
            locks: root.navigator.locks,
        });
    }

    const api = {
        ATTACHMENT_PATH: ATTACHMENT_PATH,
        INDEX_CACHE: INDEX_CACHE,
        OfflineError: OfflineError,
        classifyRequest: classifyRequest,
        createOfflineStore: createOfflineStore,
        filesOf: filesOf,
        formatBytes: formatBytes,
        openOfflineStore: openOfflineStore,
        parseRange: parseRange,
        pickSongs: pickSongs,
        sizesByKind: sizesByKind,
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }

    root.ChorOffline = api;
})(typeof self !== 'undefined' ? self : globalThis);
