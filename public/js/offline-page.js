// "Offline üben": baut die Offline-Seite (templates/offline.twig) aus dem Gerätespeicher.
//
// Aufbau, Klassen und Attribute wie in templates/partials/downloads_project.twig, damit
// Abspieler (downloads.js) und Vorschau (attachment-preview.js) unverändert greifen. Alle
// Texte kommen per textContent in die Seite: Datei- und Liednamen vergeben Mitglieder.
(function (root) {
    const MIDI_TYPES = ['audio/midi', 'audio/x-midi', 'application/x-midi'];

    const offline = typeof module !== 'undefined' && module.exports
        ? require('./offline-store.js')
        : root.ChorOffline;

    // Ohne Netz lässt sich nichts nachladen. Ein unvollständiges Projekt zeigt deshalb, was
    // da ist, und sagt dazu, dass etwas fehlt.
    function visibleProjects(index, savedIds) {
        return Object.values(index ? index.projects : {}).sort(function (left, right) {
            return left.position - right.position;
        }).map(function (entry) {
            const songs = offline.pickSongs((entry.active || entry.pending).songs, function (file) {
                return savedIds.has(file.id);
            });

            return { id: entry.id, name: entry.name, incomplete: !entry.active, songs: songs };
        }).filter(function (project) {
            return project.incomplete || project.songs.length > 0;
        });
    }

    // Wie AttachmentPreview::isModalPreviewable(): MIDI spielt nur der eigene Abspieler.
    function isModalPreviewable(file) {
        return file.previewable && !MIDI_TYPES.includes(file.mime);
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { isModalPreviewable: isModalPreviewable, visibleProjects: visibleProjects };
    }

    if (typeof document === 'undefined') {
        return;
    }

    function element(tag, className, attributes, children) {
        const node = document.createElement(tag);
        node.className = className || '';
        Object.entries(attributes || {}).forEach(function (pair) {
            node.setAttribute(pair[0], pair[1]);
        });
        node.append.apply(node, children || []);

        return node;
    }

    function icon(name) {
        return element('i', 'bi bi-' + name, { 'aria-hidden': 'true' });
    }

    function playButton(file, playerId) {
        return element('button', 'btn btn-sm btn-outline-secondary downloads-file__play', {
            type: 'button',
            'data-player-toggle': '',
            'aria-controls': playerId,
            'aria-expanded': 'false',
            title: 'Anhören: ' + file.name,
        }, [icon('play-fill'), ' ', element('span', '', { 'data-player-toggle-label': '' }, ['Anhören'])]);
    }

    function fileActions(file) {
        const actions = [];
        if (isModalPreviewable(file)) {
            actions.push(element('button', 'btn btn-outline-secondary', {
                type: 'button',
                'data-attachment-preview': '',
                'data-attachment-id': file.id,
                'data-attachment-name': file.name,
                'data-attachment-mime': file.mime,
                'data-attachment-size': file.size,
                title: 'Vorschau',
            }, [icon('eye'), ' Vorschau']));
        }
        actions.push(element('a', 'btn btn-outline-primary', {
            href: '/attachments/' + file.id + '/download',
            title: 'Herunterladen',
        }, [icon('download'), ' Download']));

        return element('div', 'btn-group btn-group-sm attachment-actions', {
            role: 'group',
            'aria-label': 'Aktionen für Anhang ' + file.name,
        }, actions);
    }

    function fileRow(file, kind, projectId) {
        const playable = kind === 'audio' || kind === 'midi';
        const playerId = 'offline-player-' + projectId + '-' + file.id;
        const row = element('li', 'downloads-file', {}, [
            element('div', 'downloads-file__main', {}, [
                element('span', 'downloads-file__name', { title: file.name }, [file.label]),
                element('span', 'downloads-file__meta', {}, [offline.formatBytes(file.size)]),
            ]),
            element(
                'div',
                'downloads-file__actions',
                {},
                (playable ? [playButton(file, playerId)] : []).concat(fileActions(file))
            ),
        ]);

        if (playable) {
            row.append(element('div', 'downloads-file__player', { id: playerId, hidden: '' }, [
                element(kind === 'audio' ? 'audio-player' : 'midi-player', '', {
                    src: '/attachments/' + file.id + '/preview',
                    'aria-label': 'Abspielen: ' + file.name,
                }),
                element('small', 'text-muted d-none media-player-fallback', { role: 'status' }, [
                    'Diese Datei lässt sich hier nicht abspielen.',
                ]),
            ]));
        }

        return row;
    }

    function songArticle(song, projectId) {
        const article = element('article', 'downloads-song', {}, [
            element('h3', 'downloads-song__title', {}, [song.title]),
        ]);
        if (song.credits) {
            article.append(element('p', 'downloads-song__credits', {}, [song.credits]));
        }
        // Wie RehearsalFileGroups: Bei wenigen Dateien spart Einklappen nichts.
        const total = song.groups.reduce(function (sum, group) {
            return sum + group.files.length;
        }, 0);
        song.groups.forEach(function (group) {
            const details = element('details', 'downloads-group', { 'data-file-kind': group.kind }, [
                element('summary', 'downloads-group__summary', {}, [
                    element('span', 'downloads-group__label', {}, [group.label]),
                    element('span', 'downloads-group__count rounded-pill', {}, [String(group.files.length)]),
                ]),
                element('ul', 'downloads-files list-unstyled mb-0', {}, group.files.map(function (file) {
                    return fileRow(file, group.kind, projectId);
                })),
            ]);
            details.open = group.kind === 'sheet' || total <= 4;
            article.append(details);
        });

        return article;
    }

    function projectSection(project, isFirst) {
        const count = project.songs.length === 1 ? '1 Lied' : project.songs.length + ' Lieder';
        const details = element('details', 'downloads-project offline-project', {}, [
            element('summary', 'offline-project__summary', {}, [
                element('h2', 'offline-project__name', {}, [project.name]),
                element('span', 'badge text-bg-secondary', {}, [count]),
            ]),
        ].concat(project.incomplete ? [
            element('p', 'offline-project__notice', {}, [
                'Nicht vollständig geladen. Öffne mit Internet das Probenmaterial und setze das Laden dort fort.',
            ]),
        ] : [], project.songs.map(function (song) {
            return songArticle(song, project.id);
        })));
        details.open = isFirst;

        return details;
    }

    async function start() {
        const status = document.querySelector('[data-offline-status]');
        const list = document.querySelector('[data-offline-projects]');
        const empty = document.querySelector('[data-offline-empty]');
        const store = offline.openOfflineStore();
        let projects = [];

        // downloads.js schließt bei DOMContentLoaded an, was dann schon dasteht. Stünde die
        // Liste vorher, reagierte jeder Abspielknopf doppelt.
        if (document.readyState === 'loading') {
            await new Promise(function (resolve) {
                document.addEventListener('DOMContentLoaded', resolve, { once: true });
            });
        }

        try {
            await root.ChorOfflineSession.ready;
            if (store) {
                await store.verify();
                projects = visibleProjects(await store.readIndex(), await store.savedFileIds());
            }
        } catch (error) {
            status.textContent = 'Der Speicher dieses Geräts lässt sich nicht lesen.';
            return;
        }

        status.hidden = true;
        empty.hidden = projects.length > 0;
        list.replaceChildren.apply(list, projects.map(function (project, position) {
            return projectSection(project, position === 0);
        }));
        root.ChorDownloads.wirePlayers(list);
    }

    // downloads.js steht vor diesem Skript und stellt ChorDownloads bereit.
    start();
})(typeof self !== 'undefined' ? self : globalThis);
