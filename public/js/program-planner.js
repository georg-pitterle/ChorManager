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

    /** Nummern und Beginnzeiten nach dem neuen Ablauf, ohne Server. */
    function refresh(list) {
        var items = itemsOf(list);
        var starts = computeStarts(list.getAttribute('data-start'), items.map(function (item) {
            var value = item.getAttribute('data-duration');
            return value === null || value === '' ? null : Number(value);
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
        });
    }

    function orderSaver(list) {
        var status = document.querySelector('[data-reorder-status]');
        var inFlight = false;
        var pending = false;
        var clearTimer = null;

        function report(message) {
            if (!status) {
                return;
            }
            status.textContent = message;
            root.clearTimeout(clearTimer);
            clearTimer = root.setTimeout(function () { status.textContent = ''; }, 2500);
        }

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

    function initReorder(list) {
        var save = orderSaver(list);
        list.classList.add('program-items--enhanced');
        list.querySelectorAll('[data-edit-toggle]').forEach(function (toggle) {
            toggle.hidden = false;
        });

        if (typeof Sortable !== 'undefined') {
            Sortable.create(list, {
                handle: '.program-item-handle',
                draggable: '.program-item',
                animation: 150,
                delay: 200,
                delayOnTouchOnly: true,
                onEnd: function (evt) {
                    if (evt.oldIndex !== evt.newIndex) {
                        save();
                    }
                }
            });
        }

        list.addEventListener('click', function (event) {
            var toggle = event.target.closest('[data-edit-toggle]');
            if (toggle) {
                var editor = document.getElementById(toggle.getAttribute('aria-controls'));
                if (editor) {
                    editor.open = !editor.open;
                }
                return;
            }

            var button = event.target.closest('[data-move]');
            if (!button) {
                return;
            }
            var item = button.closest('.program-item');
            var direction = button.getAttribute('data-move');
            var sibling = direction === 'up' ? item.previousElementSibling : item.nextElementSibling;
            if (!sibling) {
                return;
            }
            if (direction === 'up') {
                list.insertBefore(item, sibling);
            } else {
                list.insertBefore(sibling, item);
            }
            button.focus();
            save();
        });

        list.querySelectorAll('.program-item-editor').forEach(function (editor) {
            editor.addEventListener('toggle', function () {
                var toggle = list.querySelector('[data-edit-toggle][aria-controls="' + editor.id + '"]');
                if (toggle) {
                    toggle.setAttribute('aria-expanded', editor.open ? 'true' : 'false');
                }
            });
        });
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

        if (cancel) {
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
        module.exports = { computeStarts: computeStarts };
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('DOMContentLoaded', function () {
            wireCopyButton();
            document.querySelectorAll('[data-program-items]').forEach(initReorder);
            document.querySelectorAll('[data-program-item-form]').forEach(initItemForm);
            document.querySelectorAll('details.program-add').forEach(function (add) {
                add.classList.add('is-enhanced');
            });
        });
    }
})(typeof window !== 'undefined' ? window : globalThis);
