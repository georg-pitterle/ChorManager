/**
 * Programmplaner: Punkte per Ziehen oder Hoch/Runter umsortieren, Felder je
 * Punktart ein- und ausblenden.
 *
 * Nach jeder geänderten Reihenfolge geht die vollständige Liste der Punkt-IDs an
 * den Server. Antwortet er nicht mit 204, lädt die Seite neu und zeigt den
 * Stand, den der Server kennt. Nach Erfolg lädt sie ebenfalls neu, damit
 * Beginnzeiten und Nummern zum neuen Ablauf passen.
 */
(function () {
    'use strict';

    var FIELDS_BY_TYPE = {
        song: ['song'],
        external_song: ['title', 'credits', 'duration']
    };
    var FREE_FIELDS = ['title', 'duration'];

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') || '' : '';
    }

    function saveOrder(list) {
        var body = new URLSearchParams();
        list.querySelectorAll('[data-item-id]').forEach(function (item) {
            body.append('item_ids[]', item.getAttribute('data-item-id'));
        });
        list.setAttribute('aria-busy', 'true');

        fetch(list.getAttribute('data-reorder-url'), {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken() },
            body: body
        })
            .catch(function () { return null; })
            .then(function () { window.location.reload(); });
    }

    function initReorder(list) {
        if (typeof Sortable !== 'undefined') {
            Sortable.create(list, {
                handle: '.program-item-handle',
                draggable: '.program-item',
                animation: 150,
                delay: 200,
                delayOnTouchOnly: true,
                onEnd: function (evt) {
                    if (evt.oldIndex !== evt.newIndex) {
                        saveOrder(list);
                    }
                }
            });
        }

        list.addEventListener('click', function (event) {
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
            saveOrder(list);
        });
    }

    function applyType(form) {
        var select = form.querySelector('[data-program-type-select]');
        var visible = FIELDS_BY_TYPE[select.value] || FREE_FIELDS;
        form.querySelectorAll('[data-item-field]').forEach(function (field) {
            field.hidden = visible.indexOf(field.getAttribute('data-item-field')) === -1;
        });
    }

    function initItemForm(form) {
        var select = form.querySelector('[data-program-type-select]');
        var checkbox = form.querySelector('[data-booklet-checkbox]');
        var defaults = JSON.parse(form.getAttribute('data-booklet-defaults') || '{}');
        var followDefault = form.getAttribute('data-follow-booklet-default') === '1';

        if (checkbox) {
            checkbox.addEventListener('change', function () { followDefault = false; });
        }
        select.addEventListener('change', function () {
            applyType(form);
            if (followDefault && checkbox && Object.prototype.hasOwnProperty.call(defaults, select.value)) {
                checkbox.checked = defaults[select.value];
            }
        });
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

    document.addEventListener('DOMContentLoaded', function () {
        wireCopyButton();
        document.querySelectorAll('[data-program-items]').forEach(initReorder);
        document.querySelectorAll('[data-program-item-form]').forEach(initItemForm);
    });
})();
