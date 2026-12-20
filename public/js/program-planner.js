/**
 * Programmplaner: Punkte per Ziehen oder Hoch/Runter umsortieren, Felder je
 * Punktart ein- und ausblenden.
 *
 * Nach jeder geänderten Reihenfolge rechnet die Seite Nummern und Beginnzeiten
 * selbst neu (wie ProgramTimeline auf dem Server) und schickt die vollständige
 * Liste der Punkt-IDs an den Server. Nur wenn er nicht mit 204 antwortet, lädt
 * die Seite neu und zeigt den Stand, den der Server kennt. Mehrere schnelle
 * Klicks gehen nacheinander raus, der letzte Stand gewinnt.
 */
(function (root) {
    'use strict';

    var FIELDS_BY_TYPE = {
        song: ['song'],
        external_song: ['title', 'credits', 'duration']
    };
    var FREE_FIELDS = ['title', 'duration'];
    var SAVED_MESSAGE = 'Reihenfolge gespeichert';
    var DRAFT_TYPES = ['external_song', 'other'];

    function pad(number) {
        return (number < 10 ? '0' : '') + number;
    }

    /**
     * Beginnzeiten ab dem Terminbeginn ("19:30"). Ein Punkt ohne Dauer (null)
     * zählt mit null Minuten; jede Zeit danach ist geschätzt.
     *
     * Gerechnet wird am Ziffernblatt. Läuft ein Programm über die Umstellung auf
     * Sommer- oder Winterzeit, weicht das um eine Stunde vom Server ab, bis die
     * Seite neu lädt - für Konzerte hingenommen.
     */
    function computeStarts(startClock, durations) {
        var match = /^(\d{1,2}):(\d{2})$/.exec(startClock || '');
        var base = match ? Number(match[1]) * 60 + Number(match[2]) : null;
        var elapsed = 0;
        var gap = false;

        return durations.map(function (duration) {
            var start = { time: null, estimated: false };
            if (base !== null) {
                var minutes = (base + Math.floor((elapsed + 30) / 60)) % 1440;
                start = { time: pad(Math.floor(minutes / 60)) + ':' + pad(minutes % 60), estimated: gap };
            }
            if (duration === null) {
                gap = true;
            } else {
                elapsed += duration;
            }

            return start;
        });
    }

    function clockMinutes(clock) {
        var match = /^(\d{1,2}):(\d{2})$/.exec(clock || '');

        return match ? Number(match[1]) * 60 + Number(match[2]) : null;
    }

    /**
     * Teile zwischen den Pausen, wie ProgramTimeline::parts(): Jede Pause schließt
     * den Teil davor ab und zählt selbst in keinen Teil. Leere Teile entfallen,
     * ohne Pause gibt es keine. items: [{ type, duration }].
     */
    function computeParts(items) {
        var parts = [];
        var seconds = 0;
        var estimated = false;
        var count = 0;
        var hasBreak = false;

        items.forEach(function (item, index) {
            if (item.type === 'break') {
                hasBreak = true;
                if (count > 0) {
                    parts.push({ afterIndex: index, seconds: seconds, estimated: estimated });
                }
                seconds = 0;
                estimated = false;
                count = 0;
                return;
            }
            count++;
            if (item.duration === null) {
                estimated = true;
            } else {
                seconds += item.duration;
            }
        });

        if (hasBreak && count > 0) {
            parts.push({ afterIndex: null, seconds: seconds, estimated: estimated });
        }

        return parts;
    }

    /**
     * Ende des Programms und angefangene Minuten nach dem Terminende, wie
     * ProgramTimeline::endClock()/overrunMinutes(). Endet der Termin am
     * Ziffernblatt vor seinem Beginn, liegt das Ende am nächsten Tag.
     */
    function computeEnd(startClock, endClock, allDay, items) {
        var base = clockMinutes(startClock);
        if (base === null || allDay) {
            return { endClock: null, overrunMinutes: null };
        }
        var total = items.reduce(function (sum, item) {
            return sum + (item.duration === null ? 0 : item.duration);
        }, 0);
        var minutes = (base + Math.floor((total + 30) / 60)) % 1440;
        var result = { endClock: pad(Math.floor(minutes / 60)) + ':' + pad(minutes % 60), overrunMinutes: null };

        var end = clockMinutes(endClock);
        if (end !== null) {
            var endSeconds = ((end < base ? end + 1440 : end) - base) * 60;
            var over = total - endSeconds;
            result.overrunMinutes = over > 0 ? Math.ceil(over / 60) : null;
        }

        return result;
    }

    /**
     * Speicherschlange einer Zeile: Es läuft höchstens eine Anfrage. Kommen
     * währenddessen neue Werte, geht danach nur der letzte Stand raus; wer auf
     * einen übersprungenen Stand wartet, bekommt das Ergebnis dieses letzten.
     * send(payload) liefert ein Promise.
     */
    function createSaveQueue(send) {
        var running = false;
        var next = null;

        function run(payload, waiters) {
            var sending;
            running = true;
            try {
                sending = Promise.resolve(send(payload));
            } catch (error) {
                sending = Promise.reject(error);
            }
            sending.then(function (result) {
                waiters.forEach(function (waiter) { waiter.resolve(result); });
                finish();
            }, function (error) {
                waiters.forEach(function (waiter) { waiter.reject(error); });
                finish();
            });
        }

        function finish() {
            running = false;
            if (next !== null) {
                var queued = next;
                next = null;
                run(queued.payload, queued.waiters);
            }
        }

        return {
            push: function (payload) {
                return new Promise(function (resolve, reject) {
                    var waiter = { resolve: resolve, reject: reject };
                    if (!running) {
                        run(payload, [waiter]);
                    } else if (next !== null) {
                        next.payload = payload;
                        next.waiters.push(waiter);
                    } else {
                        next = { payload: payload, waiters: [waiter] };
                    }
                });
            }
        };
    }

    /** Lied (extern) und Sonstiges brauchen einen Titel, bevor sie gespeichert werden. */
    function isDraft(type, title) {
        return DRAFT_TYPES.indexOf(type) !== -1 && String(title || '').trim() === '';
    }

    /** Stellen zum Einfügen, ab 1: vor jedem Punkt und nach dem letzten. */
    function insertionSlots(count) {
        var slots = [];
        for (var position = 1; position <= count + 1; position++) {
            slots.push(position);
        }

        return slots;
    }

    /** Gesamtdauer wie DurationFormat::total(): "42 min", ab einer Stunde "1:05 h". */
    function formatTotal(seconds) {
        var minutes = Math.floor((seconds + 30) / 60);
        if (minutes < 60) {
            return minutes + ' min';
        }

        return Math.floor(minutes / 60) + ':' + pad(minutes % 60) + ' h';
    }

    function formatDuration(seconds) {
        return Math.floor(seconds / 60) + ':' + pad(seconds % 60);
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') || '' : '';
    }

    function itemsOf(list) {
        return Array.prototype.slice.call(list.querySelectorAll('[data-item-id]'));
    }

    function durationOf(item) {
        var value = item.getAttribute('data-duration');
        return value === null || value === '' ? null : Number(value);
    }

    function setHidden(element, hidden) {
        if (element) {
            element.hidden = hidden;
        }
    }

    /**
     * Nummern, Beginnzeiten, Teilsummen und Kopfzeile nach dem neuen Ablauf,
     * ohne Server - mit denselben Regeln wie ProgramTimeline.
     */
    function refresh(list) {
        var items = itemsOf(list);
        var timeline = items.map(function (item) {
            return { type: item.getAttribute('data-type'), duration: durationOf(item) };
        });
        var starts = computeStarts(list.getAttribute('data-start'), timeline.map(function (entry) {
            return entry.duration;
        }));

        items.forEach(function (item, index) {
            var position = item.querySelector('[data-item-position]');
            if (position) {
                position.textContent = String(index + 1);
            }
            var start = item.querySelector('[data-item-start]');
            if (start && starts[index].time !== null) {
                start.textContent = (starts[index].estimated ? '≈ ' : '') + starts[index].time;
                start.classList.toggle('is-estimated', starts[index].estimated);
                if (starts[index].estimated) {
                    start.setAttribute('title', start.getAttribute('data-estimated-title') || '');
                } else {
                    start.removeAttribute('title');
                }
            }
            var part = item.querySelector('[data-part-total]');
            if (part) {
                part.hidden = true;
                part.textContent = '';
            }
        });

        var final = document.querySelector('[data-program-final-part]');
        setHidden(final, true);
        computeParts(timeline).forEach(function (entry, number) {
            var label = (number + 1) + '. Teil · ' + (entry.estimated ? '≈ ' : '') + formatTotal(entry.seconds);
            var target = entry.afterIndex === null
                ? final
                : items[entry.afterIndex].querySelector('[data-part-total]');
            if (target) {
                target.textContent = label;
                target.hidden = false;
            }
        });

        refreshHeader(list, items, timeline);
    }

    function refreshHeader(list, items, timeline) {
        var missing = items.filter(function (item) { return durationOf(item) === null; });
        var total = timeline.reduce(function (sum, entry) {
            return sum + (entry.duration === null ? 0 : entry.duration);
        }, 0);
        var totalValue = document.querySelector('.program-total-value');
        if (totalValue) {
            totalValue.textContent = formatTotal(total);
        }

        var end = computeEnd(list.getAttribute('data-start'), list.getAttribute('data-end'), false, timeline);
        var endValue = document.querySelector('[data-program-end]');
        if (endValue && end.endClock !== null) {
            endValue.textContent = (missing.length > 0 ? '≈ ' : '') + end.endClock;
        }

        var gapNote = document.querySelector('[data-program-gap-note]');
        var gapLink = document.querySelector('[data-program-gap-link]');
        setHidden(gapNote, missing.length === 0);
        if (gapLink && missing.length > 0) {
            gapLink.setAttribute('href', '#' + missing[0].id);
            gapLink.textContent = missing.length + (missing.length === 1 ? ' Punkt' : ' Punkte') + ' ohne Dauer';
        }

        var overrun = document.querySelector('[data-program-overrun]');
        var overrunMinutes = document.querySelector('[data-program-overrun-minutes]');
        setHidden(overrun, end.overrunMinutes === null);
        if (overrunMinutes && end.overrunMinutes !== null) {
            overrunMinutes.textContent = String(end.overrunMinutes);
        }

        var empty = list.querySelector('.program-item') === null;
        setHidden(document.querySelector('[data-program-empty]'), !empty);
        list.classList.toggle('is-empty', empty);
    }

    function statusReporter() {
        var status = document.querySelector('[data-reorder-status]');
        var clearTimer = null;

        return function report(message) {
            if (!status) {
                return;
            }
            status.textContent = message;
            root.clearTimeout(clearTimer);
            clearTimer = root.setTimeout(function () { status.textContent = ''; }, 2500);
        };
    }

    function orderSaver(list, report) {
        var inFlight = false;
        var pending = false;

        function send() {
            var body = new URLSearchParams();
            itemsOf(list).forEach(function (item) {
                body.append('item_ids[]', item.getAttribute('data-item-id'));
            });
            inFlight = true;
            pending = false;
            list.setAttribute('aria-busy', 'true');

            fetch(list.getAttribute('data-reorder-url'), {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken() },
                body: body
            })
                .then(function (response) { return response.status === 204; })
                .catch(function () { return false; })
                .then(function (saved) {
                    inFlight = false;
                    if (!saved) {
                        root.location.reload();
                        return;
                    }
                    if (pending) {
                        send();
                        return;
                    }
                    list.removeAttribute('aria-busy');
                    report(SAVED_MESSAGE);
                });
        }

        return function save() {
            refresh(list);
            if (inFlight) {
                pending = true;
                return;
            }
            send();
        };
    }

    /**
     * Anfrage an eine Schreibroute des Planers. Liefert { status, data }; ein
     * Netzfehler oder eine Antwort ohne JSON wird zum Fehler.
     */
    function postJson(url, body) {
        return fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken(), Accept: 'application/json' },
            body: body
        }).then(function (response) {
            return response.json().then(function (data) {
                return { status: response.status, data: data };
            });
        });
    }

    function parseRow(html) {
        var holder = document.createElement('ol');
        holder.innerHTML = html.trim();
        return holder.firstElementChild;
    }

    /**
     * Der Planer: Palette, Einfügestellen, Zeilen bearbeiten mit automatischem
     * Speichern, Entfernen mit Rückgängig.
     */
    function initPlanner(list) {
        var baseUrl = '/programs/' + list.getAttribute('data-program-id');
        var report = statusReporter();
        var saveOrder = orderSaver(list, report);
        var panel = document.querySelector('[data-program-palette-panel]');
        var queues = new WeakMap();
        var choice = null;
        var choiceButton = null;
        var insertBar = null;
        var undoTimer = null;

        list.classList.add('program-items--enhanced');
        itemsOf(list).forEach(enhanceRow);
        document.querySelectorAll('details.program-add').forEach(function (add) {
            add.hidden = panel !== null;
            add.classList.add('is-enhanced');
        });

        // --- Zeilen öffnen und schließen ---------------------------------------

        function enhanceRow(item) {
            var main = item.querySelector('.program-item-main');
            var editor = item.querySelector('.program-item-editor');
            if (!main || !editor) {
                return;
            }
            main.setAttribute('tabindex', '0');
            main.setAttribute('role', 'button');
            main.setAttribute('aria-controls', editor.id);
            main.setAttribute('aria-expanded', editor.open ? 'true' : 'false');
            setHidden(item.querySelector('[data-editor-close]'), false);
            // Gespeichert wird beim Verlassen eines Felds; Knöpfe zum Absenden und
            // Zurücksetzen wären in der offenen Zeile irreführend.
            editor.querySelectorAll('.program-item-form-actions').forEach(function (actions) {
                actions.hidden = true;
            });
        }

        /**
         * Eine Zeile mit Prüffehler oder gescheitertem Speichern bleibt offen, bis
         * gespeichert ist - zugeklappt zeigte sie den alten Stand des Servers, und
         * die Änderung sähe gespeichert aus. Statt zuzuklappen geht der Fokus an
         * die Stelle, die noch etwas braucht.
         */
        function blockingField(item) {
            return item.querySelector('.is-invalid, [data-row-failure]');
        }

        function openRow(item, focusField) {
            var editor = item.querySelector('.program-item-editor');
            var blocked = null;
            list.querySelectorAll('.program-item-editor[open]').forEach(function (other) {
                if (other !== editor && !closeRow(other.closest('.program-item'), false)) {
                    blocked = other;
                }
            });
            if (blocked) {
                return false;
            }
            editor.open = true;
            item.querySelector('.program-item-main').setAttribute('aria-expanded', 'true');
            item.classList.add('is-open');
            if (focusField) {
                focusFirstField(item, focusField === true ? null : focusField);
            }
            return true;
        }

        // Wohin der Fokus nach dem Einfügen geht: bei einer Rede zählt meist, wer
        // spricht; nach dem Titel eines Entwurfs geht es mit dem nächsten Feld weiter.
        var FOCUS_AFTER_INSERT = { speech: 'performers' };
        var FOCUS_AFTER_TITLE = { external_song: 'composer', other: 'duration' };

        function focusFirstField(item, name) {
            var editor = item.querySelector('.program-item-editor');
            var wanted = name || FOCUS_AFTER_INSERT[item.getAttribute('data-type')];
            var field = wanted ? editor.querySelector('[name="' + wanted + '"]') : null;
            if (!field || field.closest('[hidden]')) {
                field = editor.querySelector('[data-item-field]:not([hidden]) input:not([type=hidden]), '
                    + '[data-item-field]:not([hidden]) select, [data-item-field]:not([hidden]) textarea');
            }
            (field || editor.querySelector('select, input:not([type=hidden])')).focus();
        }

        function closeRow(item, focusRow) {
            var blocking = blockingField(item);
            if (blocking) {
                blocking.focus();
                return false;
            }
            var editor = item.querySelector('.program-item-editor');
            editor.open = false;
            item.classList.remove('is-open');
            var main = item.querySelector('.program-item-main');
            main.setAttribute('aria-expanded', 'false');
            if (focusRow) {
                main.focus();
            }
            return true;
        }

        list.addEventListener('click', function (event) {
            var main = event.target.closest('.program-item-main');
            if (main && !event.target.closest('.program-item-handle, a, button')) {
                var item = main.closest('.program-item');
                if (item.querySelector('.program-item-editor').open) {
                    closeRow(item, false);
                } else {
                    openRow(item, false);
                }
                return;
            }
            var close = event.target.closest('[data-editor-close]');
            if (close) {
                closeRow(close.closest('.program-item'), true);
                return;
            }
            var move = event.target.closest('[data-move]');
            if (move) {
                moveRow(move);
                return;
            }
            var slot = event.target.closest('[data-slot]');
            if (slot) {
                var position = Number(slot.getAttribute('data-slot'));
                var picked = choice;
                endInsert();
                insertAt(picked, position);
            }
        });

        list.addEventListener('keydown', function (event) {
            var main = event.target.closest('.program-item-main');
            if (main && event.target === main && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                main.click();
            }
        });

        function moveRow(button) {
            var item = button.closest('.program-item');
            var direction = button.getAttribute('data-move');
            var sibling = direction === 'up' ? item.previousElementSibling : item.nextElementSibling;
            while (sibling && !sibling.hasAttribute('data-item-id')) {
                sibling = direction === 'up' ? sibling.previousElementSibling : sibling.nextElementSibling;
            }
            if (!sibling) {
                return;
            }
            list.insertBefore(item, direction === 'up' ? sibling : sibling.nextElementSibling);
            button.focus();
            saveOrder();
        }

        // --- Speichern in der Zeile ----------------------------------------------

        function clearErrors(form) {
            form.querySelectorAll('.is-invalid').forEach(function (field) {
                field.classList.remove('is-invalid');
                field.removeAttribute('aria-invalid');
                var described = (field.getAttribute('aria-describedby') || '').split(' ').filter(function (id) {
                    return id !== '' && id.indexOf('-error') === -1;
                });
                field.setAttribute('aria-describedby', described.join(' '));
            });
            form.querySelectorAll('[data-field-error]').forEach(function (error) { error.remove(); });
        }

        function showError(form, field, message) {
            var input = field ? form.querySelector('[name="' + field + '"]') : null;
            var error = document.createElement('div');
            error.className = 'invalid-feedback d-block';
            error.setAttribute('data-field-error', '');
            error.textContent = message;
            if (input) {
                error.id = (input.id || field) + '-error';
                input.classList.add('is-invalid');
                input.setAttribute('aria-invalid', 'true');
                input.setAttribute('aria-describedby',
                    ((input.getAttribute('aria-describedby') || '') + ' ' + error.id).trim());
                input.insertAdjacentElement('afterend', error);
            } else {
                form.insertAdjacentElement('afterbegin', error);
            }
        }

        function showRowFailure(item, retry) {
            var actions = item.querySelector('.program-item-editor-actions');
            var existing = item.querySelector('[data-row-failure]');
            if (existing) {
                existing.remove();
            }
            var failure = document.createElement('button');
            failure.type = 'button';
            failure.className = 'btn btn-sm btn-link text-danger program-item-failure';
            failure.setAttribute('data-row-failure', '');
            failure.textContent = 'Nicht gespeichert – erneut versuchen';
            failure.addEventListener('click', function () {
                failure.remove();
                retry();
            });
            if (actions) {
                actions.insertAdjacentElement('afterbegin', failure);
            }
        }

        /** Übernimmt den neuen Ruhezustand, lässt die offenen Felder unberührt. */
        function applyRow(item, html) {
            var fresh = parseRow(html);
            if (!fresh) {
                return;
            }
            ['data-type', 'data-duration', 'data-song-id', 'class'].forEach(function (name) {
                var value = fresh.getAttribute(name);
                if (name === 'class' && item.classList.contains('is-open')) {
                    value += ' is-open';
                }
                item.setAttribute(name, value === null ? '' : value);
            });
            var oldMain = item.querySelector('.program-item-main');
            var newMain = fresh.querySelector('.program-item-main');
            item.replaceChild(newMain, oldMain);
            var oldBreak = item.querySelector('.program-break');
            var newBreak = fresh.querySelector('.program-break');
            if (oldBreak) {
                oldBreak.remove();
            }
            if (newBreak) {
                item.insertBefore(newBreak, item.firstChild);
            }
            enhanceRow(item);
        }

        function updatePalette(plannedIds) {
            if (!panel || !Array.isArray(plannedIds)) {
                return;
            }
            var open = [];
            panel.querySelectorAll('[data-palette-song]').forEach(function (button) {
                var id = Number(button.getAttribute('data-palette-song'));
                button.hidden = plannedIds.indexOf(id) !== -1;
                if (!button.hidden) {
                    open.push(id);
                }
            });
            setHidden(panel.querySelector('[data-palette-songs-done]'), open.length > 0);
            var appendAll = panel.querySelector('[data-palette-append-all]');
            if (appendAll) {
                appendAll.querySelectorAll('input[name="song_ids[]"]').forEach(function (input) { input.remove(); });
                open.forEach(function (id) {
                    var input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'song_ids[]';
                    input.value = String(id);
                    appendAll.insertBefore(input, appendAll.firstChild);
                });
                appendAll.hidden = open.length < 2;
            }
        }

        function queueOf(item) {
            if (!queues.has(item)) {
                queues.set(item, createSaveQueue(function (body) {
                    return postJson(baseUrl + '/items/' + item.getAttribute('data-item-id'), body);
                }));
            }
            return queues.get(item);
        }

        function saveRow(form) {
            var item = form.closest('.program-item');
            if (!item || !item.hasAttribute('data-item-id')) {
                return;
            }
            var body = new URLSearchParams(new FormData(form));
            queueOf(item).push(body).then(function (result) {
                clearErrors(form);
                if (result.status === 422) {
                    showError(form, result.data.field, result.data.message);
                    reopen(item);
                    return;
                }
                if (result.status !== 200) {
                    showRowFailure(item, function () { saveRow(form); });
                    reopen(item);
                    return;
                }
                var failure = item.querySelector('[data-row-failure]');
                if (failure) {
                    failure.remove();
                }
                var original = form.querySelector('[data-duration-original]');
                var duration = form.querySelector('[data-duration-input]');
                if (original && duration) {
                    original.value = duration.value;
                }
                applyRow(item, result.data.html);
                updatePalette(result.data.planned_song_ids);
                refresh(list);
                report('Gespeichert');
            }, function () {
                showRowFailure(item, function () { saveRow(form); });
                reopen(item);
            });
        }

        // Wurde die Zeile zugeklappt, während das Speichern noch lief, und ging es
        // schief, klappt sie wieder auf - sonst sähe die Änderung gespeichert aus.
        function reopen(item) {
            if (!item.querySelector('.program-item-editor').open) {
                openRow(item, false);
            }
        }

        list.addEventListener('change', function (event) {
            var form = event.target.closest('.program-item-editor [data-program-item-form]');
            if (form) {
                saveRow(form);
            }
        });

        list.addEventListener('submit', function (event) {
            var form = event.target;
            if (form.matches('[data-item-delete]')) {
                event.preventDefault();
                removeRow(form.closest('.program-item'));
                return;
            }
            if (form.matches('.program-item-editor [data-program-item-form]')) {
                event.preventDefault();
                saveRow(form);
            }
        });

        // --- Entfernen und Rückgängig --------------------------------------------

        function removeRow(item) {
            // Ein zweiter Klick, während das Entfernen läuft, schickte eine zweite
            // Anfrage auf einen Punkt, den es dann nicht mehr gibt.
            if (item.hasAttribute('data-removing')) {
                return;
            }
            item.setAttribute('data-removing', '');
            var id = item.getAttribute('data-item-id');
            postJson(baseUrl + '/items/' + id + '/delete', new URLSearchParams()).then(function (result) {
                if (result.status !== 200) {
                    root.location.reload();
                    return;
                }
                var next = item.nextElementSibling || item.previousElementSibling;
                item.remove();
                updatePalette(result.data.planned_song_ids);
                refresh(list);
                offerUndo(result.data.restore);
                var focusTarget = (next && next.querySelector('.program-item-main'))
                    || document.getElementById('program-items-title');
                if (focusTarget) {
                    focusTarget.focus();
                }
            }, function () {
                item.removeAttribute('data-removing');
                showRowFailure(item, function () { removeRow(item); });
            });
        }

        /**
         * Fehler beim Einfügen oder Wiederherstellen: als Hinweis über dem Ablauf,
         * der stehen bleibt, bis die nächste Einfügung gelingt - nicht in der
         * Statuszeile, die Erledigtes mit Häkchen meldet und nach Sekunden leert.
         */
        function showInsertError(message) {
            var error = document.querySelector('[data-program-error]');
            if (!error) {
                error = document.createElement('p');
                error.className = 'program-error';
                error.setAttribute('data-program-error', '');
                error.setAttribute('role', 'alert');
                var head = document.querySelector('.program-flow-head');
                if (head) {
                    head.insertAdjacentElement('afterend', error);
                }
            }
            error.textContent = message;
        }

        function clearInsertError() {
            var error = document.querySelector('[data-program-error]');
            if (error) {
                error.remove();
            }
        }

        function failureMessage(result) {
            return result && result.data && result.data.message
                ? result.data.message
                : 'Nicht gespeichert – keine Verbindung oder Fehler am Server.';
        }

        /**
         * "Entfernt · Rückgängig" über dem Ablauf. Scheitert das Wiederherstellen,
         * bleibt die Leiste mit dem Grund stehen, statt die Angaben still zu verwerfen.
         * Solange Maus oder Fokus auf der Leiste sind, läuft die Zeit nicht ab.
         */
        function offerUndo(restore, failure) {
            var head = document.querySelector('.program-flow-head');
            var existing = document.querySelector('[data-program-undo]');
            if (existing) {
                existing.remove();
            }
            root.clearTimeout(undoTimer);
            var bar = document.createElement('div');
            bar.className = 'program-undo' + (failure ? ' is-failed' : '');
            bar.setAttribute('data-program-undo', '');
            bar.setAttribute('role', failure ? 'alert' : 'status');
            bar.appendChild(document.createTextNode(failure
                ? 'Nicht wiederhergestellt: ' + failure + ' · '
                : 'Entfernt · '));
            var undo = document.createElement('button');
            undo.type = 'button';
            undo.className = 'btn btn-sm btn-link p-0 align-baseline';
            undo.textContent = failure ? 'Erneut versuchen' : 'Rückgängig';
            undo.addEventListener('click', function () {
                root.clearTimeout(undoTimer);
                bar.remove();
                var body = new URLSearchParams();
                Object.keys(restore).forEach(function (key) {
                    body.append(key, restore[key] === null ? '' : String(restore[key]));
                });
                create(body, placeholderAt(Number(restore.position)), false, function (message, placeholder) {
                    placeholder.remove();
                    refresh(list);
                    offerUndo(restore, message);
                });
            });
            bar.appendChild(undo);
            if (head) {
                head.insertAdjacentElement('afterend', bar);
            }
            if (failure) {
                return;
            }
            function startTimer() {
                root.clearTimeout(undoTimer);
                undoTimer = root.setTimeout(function () { bar.remove(); }, 8000);
            }
            ['mouseenter', 'focusin'].forEach(function (name) {
                bar.addEventListener(name, function () { root.clearTimeout(undoTimer); });
            });
            ['mouseleave', 'focusout'].forEach(function (name) {
                bar.addEventListener(name, startTimer);
            });
            startTimer();
        }

        // --- Einfügen -------------------------------------------------------------

        /** Ein Platzhalter an der Stelle (ab 1), bis der Server die Zeile schickt. */
        function placeholderAt(position) {
            var placeholder = document.createElement('li');
            placeholder.className = 'program-item program-item--pending';
            placeholder.textContent = 'Wird eingefügt …';
            var items = itemsOf(list);
            var before = items[position - 1] || null;
            list.insertBefore(placeholder, before);
            return placeholder;
        }

        function positionOf(element) {
            var position = 1;
            var node = element.previousElementSibling;
            while (node) {
                if (node.hasAttribute('data-item-id')) {
                    position++;
                }
                node = node.previousElementSibling;
            }
            return position;
        }

        /**
         * Legt den Punkt an der Stelle des Platzhalters an und öffnet ihn.
         * onFail(message, placeholder) entscheidet, was mit dem Platzhalter
         * geschieht; ohne onFail verschwindet er und der Grund steht über dem Ablauf.
         */
        function create(body, placeholder, focusField, onFail) {
            var fail = onFail || function (message) {
                placeholder.remove();
                refresh(list);
                showInsertError(message);
            };
            body.set('position', String(positionOf(placeholder)));
            return postJson(baseUrl + '/items', body).then(function (result) {
                if (result.status !== 201) {
                    fail(failureMessage(result), placeholder);
                    return;
                }
                if (!placeholder.isConnected) {
                    // Inzwischen verworfen: den gerade angelegten Punkt wieder entfernen.
                    postJson(baseUrl + '/items/' + result.data.item_id + '/delete', new URLSearchParams());
                    return;
                }
                clearInsertError();
                var row = parseRow(result.data.html);
                list.replaceChild(row, placeholder);
                row.querySelectorAll('[data-program-item-form]').forEach(initItemForm);
                enhanceRow(row);
                updatePalette(result.data.planned_song_ids);
                refresh(list);
                openRow(row, focusField);
                if (!focusField) {
                    row.querySelector('.program-item-main').focus();
                }
            }, function () {
                fail(failureMessage(null), placeholder);
            });
        }

        /**
         * Entwurf für Lied (extern) und Sonstiges: nur ein Titelfeld. Gespeichert
         * wird mit Enter oder wenn der Fokus den Entwurf verlässt - nicht schon beim
         * Wechsel auf "Verwerfen", sonst legte das Verwerfen den Punkt an.
         * Scheitert das Speichern, bleibt der Entwurf mit seinem Titel stehen.
         */
        function draftAt(position, picked) {
            var draft = placeholderAt(position);
            draft.className = 'program-item program-item--draft is-open';
            draft.textContent = '';
            var inputId = 'program-draft-title';
            draft.innerHTML = '<div class="program-draft">'
                + '<span class="program-item-type"></span>'
                + '<label class="form-label" for="' + inputId + '">Titel</label>'
                + '<input type="text" class="form-control" id="' + inputId + '" maxlength="255"'
                + ' aria-describedby="' + inputId + '-help">'
                + '<div class="form-text" id="' + inputId + '-help"></div>'
                + '<button type="button" class="btn btn-sm btn-outline-secondary" data-draft-cancel>Verwerfen</button>'
                + '</div>';
            draft.querySelector('.program-item-type').textContent = picked.label;
            var input = draft.querySelector('input');
            var help = draft.querySelector('.form-text');
            var cancel = draft.querySelector('[data-draft-cancel]');
            var hint = 'Gespeichert wird, sobald ein Titel dasteht.';
            help.textContent = hint;
            var saving = false;
            var discarded = false;

            function commit() {
                if (saving || discarded || !draft.isConnected || isDraft(picked.type, input.value)) {
                    return;
                }
                saving = true;
                input.classList.remove('is-invalid');
                help.textContent = hint;
                var body = new URLSearchParams();
                body.set('type', picked.type);
                body.set('title', input.value.trim());
                create(body, draft, FOCUS_AFTER_TITLE[picked.type] || true, function (message) {
                    saving = false;
                    input.classList.add('is-invalid');
                    input.setAttribute('aria-invalid', 'true');
                    help.textContent = message === failureMessage(null)
                        ? 'Nicht gespeichert – Enter versucht es erneut.'
                        : message;
                });
            }

            function discard() {
                discarded = true;
                draft.remove();
                refresh(list);
            }

            input.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    commit();
                }
                if (event.key === 'Escape') {
                    event.stopPropagation();
                    discard();
                }
            });
            draft.addEventListener('focusout', function (event) {
                if (!draft.contains(event.relatedTarget)) {
                    commit();
                }
            });
            // Vor dem Fokuswechsel: Ein Klick auf "Verwerfen" darf nichts mehr anlegen,
            // auch in Browsern, die einem Knopf beim Klicken keinen Fokus geben.
            cancel.addEventListener('pointerdown', function () { discarded = true; });
            cancel.addEventListener('click', discard);
            input.focus();
        }

        function insertAt(picked, position) {
            if (!picked) {
                return;
            }
            if (isDraft(picked.type, '')) {
                draftAt(position, picked);
                return;
            }
            var body = new URLSearchParams();
            body.set('type', picked.songId ? 'song' : picked.type);
            if (picked.songId) {
                body.set('song_id', picked.songId);
            }
            create(body, placeholderAt(position), true);
        }

        function pickedFrom(button) {
            var songId = button.getAttribute('data-palette-song');
            return {
                type: songId ? 'song' : button.getAttribute('data-palette-type'),
                songId: songId,
                label: button.textContent.trim()
            };
        }

        function startInsert(button) {
            endInsert();
            choice = pickedFrom(button);
            choiceButton = button;
            button.setAttribute('aria-pressed', 'true');
            closeSheet();

            var items = itemsOf(list);
            insertionSlots(items.length).forEach(function (position) {
                var slot = document.createElement('li');
                slot.className = 'program-slot';
                slot.innerHTML = '<button type="button" class="program-slot-button"></button>';
                var slotButton = slot.querySelector('button');
                slotButton.setAttribute('data-slot', String(position));
                slotButton.textContent = 'hier einfügen';
                slotButton.setAttribute('aria-label', choice.label + ' an Stelle ' + position + ' einfügen');
                list.insertBefore(slot, items[position - 1] || null);
            });

            insertBar = document.createElement('div');
            insertBar.className = 'program-insert-bar';
            insertBar.setAttribute('role', 'status');
            insertBar.appendChild(document.createTextNode(choice.label + ': Stelle wählen'));
            var cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'btn btn-sm btn-outline-secondary';
            cancel.textContent = 'Abbrechen';
            cancel.addEventListener('click', function () {
                var origin = button;
                endInsert();
                origin.focus();
            });
            insertBar.appendChild(cancel);
            list.insertAdjacentElement('beforebegin', insertBar);
            list.classList.add('is-inserting');

            var first = list.querySelector('[data-slot]');
            if (first) {
                first.focus();
            }
        }

        function endInsert() {
            choice = null;
            list.classList.remove('is-inserting');
            list.querySelectorAll('.program-slot').forEach(function (slot) { slot.remove(); });
            if (insertBar) {
                insertBar.remove();
                insertBar = null;
            }
            document.querySelectorAll('[data-palette-type][aria-pressed], [data-palette-song][aria-pressed]')
                .forEach(function (button) { button.removeAttribute('aria-pressed'); });
        }

        // --- Palette --------------------------------------------------------------

        function closeSheet() {
            if (!panel) {
                return;
            }
            panel.classList.remove('is-open');
            var toggle = panel.querySelector('[data-palette-toggle]');
            if (toggle) {
                toggle.setAttribute('aria-expanded', 'false');
            }
        }

        if (panel) {
            panel.hidden = false;
            document.body.classList.add('has-program-palette');
            panel.addEventListener('click', function (event) {
                var toggle = event.target.closest('[data-palette-toggle]');
                if (toggle) {
                    var open = !panel.classList.contains('is-open');
                    panel.classList.toggle('is-open', open);
                    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                    return;
                }
                var button = event.target.closest('[data-palette-type], [data-palette-song]');
                if (button) {
                    startInsert(button);
                }
            });
        }

        // Ein Tipp neben den aufgeklappten Bogen klappt ihn zu.
        document.addEventListener('click', function (event) {
            if (panel && panel.classList.contains('is-open') && !panel.contains(event.target)) {
                closeSheet();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') {
                return;
            }
            if (choice !== null) {
                var origin = choiceButton;
                endInsert();
                if (origin && origin.offsetParent !== null) {
                    origin.focus();
                } else if (panel) {
                    panel.querySelector('[data-palette-toggle]').focus();
                }
                return;
            }
            closeSheet();
        });

        // --- Ziehen (am Desktop auch aus der Palette) -----------------------------

        if (typeof Sortable !== 'undefined') {
            var desktop = root.matchMedia ? root.matchMedia('(min-width: 992px) and (pointer: fine)') : null;
            Sortable.create(list, {
                group: { name: 'program', put: true },
                handle: '.program-item-handle',
                draggable: '.program-item',
                animation: root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 150,
                delay: 200,
                delayOnTouchOnly: true,
                onEnd: function (evt) {
                    if (evt.oldIndex !== evt.newIndex) {
                        saveOrder();
                    }
                },
                onAdd: function (evt) {
                    var button = evt.item.querySelector('[data-palette-type], [data-palette-song]');
                    var position = positionOf(evt.item);
                    evt.item.remove();
                    endInsert();
                    if (button) {
                        insertAt(pickedFrom(button), position);
                    }
                }
            });
            if (panel && desktop && desktop.matches) {
                panel.querySelectorAll('[data-program-palette]').forEach(function (palette) {
                    Sortable.create(palette, {
                        group: { name: 'program', pull: 'clone', put: false },
                        sort: false,
                        draggable: 'li',
                        filter: '[hidden]'
                    });
                });
            }
        }
    }

    function applyType(form) {
        var select = form.querySelector('[data-program-type-select]');
        var songFields = form.getAttribute('data-song-duration') === '1'
            ? ['song', 'duration', 'song-duration-note']
            : FIELDS_BY_TYPE.song;
        var visible = select.value === 'song' ? songFields : (FIELDS_BY_TYPE[select.value] || FREE_FIELDS);
        form.querySelectorAll('[data-item-field]').forEach(function (field) {
            field.hidden = visible.indexOf(field.getAttribute('data-item-field')) === -1;
        });
    }

    function initItemForm(form) {
        var select = form.querySelector('[data-program-type-select]');
        var checkbox = form.querySelector('[data-booklet-checkbox]');
        var songSelect = form.querySelector('[data-song-select]');
        var duration = form.querySelector('[data-duration-input]');
        var durationSongId = form.querySelector('[data-duration-song-id]');
        var durationOriginal = form.querySelector('[data-duration-original]');
        var cancel = form.querySelector('[data-form-cancel]');
        var songDurationEnabled = form.getAttribute('data-song-duration') === '1';

        // Das Dauerfeld zeigt danach die Länge des gewählten Lieds aus dem Repertoire,
        // samt Lied und Ausgangswert - unverändert gespeichert, schreibt es nichts.
        function takeSongDuration() {
            if (!songSelect || !duration || !durationSongId || !durationOriginal) {
                return;
            }
            var option = songSelect.options[songSelect.selectedIndex];
            var seconds = option ? option.getAttribute('data-duration') : '';
            var value = songDurationEnabled && seconds ? formatDuration(Number(seconds)) : '';
            duration.value = value;
            durationOriginal.value = value;
            durationSongId.value = option ? option.value : '';
        }
        var defaults = JSON.parse(form.getAttribute('data-booklet-defaults') || '{}');
        var followDefault = form.getAttribute('data-follow-booklet-default') === '1';

        if (checkbox) {
            checkbox.addEventListener('change', function () { followDefault = false; });
        }
        select.addEventListener('change', function () {
            applyType(form);
            if (select.value === 'song') {
                takeSongDuration();
            } else if (durationSongId) {
                durationSongId.value = '';
            }
            if (followDefault && checkbox && Object.prototype.hasOwnProperty.call(defaults, select.value)) {
                checkbox.checked = defaults[select.value];
            }
        });

        if (songSelect) {
            songSelect.addEventListener('change', takeSongDuration);
        }

        if (cancel && !form.closest('.program-item-editor')) {
            cancel.hidden = false;
            cancel.addEventListener('click', function () {
                form.reset();
                applyType(form);
                var details = form.closest('details');
                if (!details) {
                    return;
                }
                details.open = false;
                // Der Fokus geht dorthin zurück, wo das Formular aufgeklappt wurde.
                var opener = document.querySelector('[data-edit-toggle][aria-controls="' + details.id + '"]')
                    || details.querySelector('summary');
                if (opener) {
                    opener.focus();
                }
            });
        }
        applyType(form);
    }

    /**
     * Knopf "Als Text kopieren": legt den Programmheft-Text in die Zwischenablage.
     * Ohne sicheren Kontext (http) fehlt navigator.clipboard; dann klappt der
     * Knopf das Textfeld auf und markiert es, damit man selbst kopieren kann.
     */
    function wireCopyButton() {
        const button = document.querySelector('[data-copy-target]');
        if (!button) {
            return;
        }
        const target = document.querySelector(button.dataset.copyTarget);
        const label = button.querySelector('[data-copy-label]');
        if (!target || !label) {
            return;
        }
        const originalLabel = label.textContent;
        let resetTimer = null;

        function report(message) {
            label.textContent = message;
            window.clearTimeout(resetTimer);
            resetTimer = window.setTimeout(function () {
                label.textContent = originalLabel;
            }, 2000);
        }

        function selectForManualCopy() {
            const details = target.closest('details');
            if (details) {
                details.open = true;
            }
            target.focus();
            target.select();
            report(button.dataset.copyFailed);
        }

        button.addEventListener('click', function () {
            if (!navigator.clipboard || !navigator.clipboard.writeText) {
                selectForManualCopy();
                return;
            }
            navigator.clipboard.writeText(target.value).then(function () {
                report(button.dataset.copyDone);
            }).catch(selectForManualCopy);
        });
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            computeStarts: computeStarts,
            computeParts: computeParts,
            computeEnd: computeEnd,
            createSaveQueue: createSaveQueue,
            isDraft: isDraft,
            insertionSlots: insertionSlots
        };
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('DOMContentLoaded', function () {
            wireCopyButton();
            document.querySelectorAll('[data-program-item-form]').forEach(initItemForm);
            document.querySelectorAll('[data-program-items]').forEach(initPlanner);
        });
    }
})(typeof window !== 'undefined' ? window : globalThis);
