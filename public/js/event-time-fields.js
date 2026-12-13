// Datum und Uhrzeit im Termin-Formular (Anlegen und Bearbeiten):
// - "ganztägig" blendet die Uhrzeiten aus und nimmt ihnen die Pflicht.
// - "bis" folgt "von", solange es niemand selbst gesetzt hat.
// - Serien liegen immer an einem Tag, deshalb verschwindet "bis" bei einer Serie.
(function (root) {
    'use strict';

    /**
     * Das "bis", das nach einer Änderung von "von" gelten soll: Es folgt, wenn
     * es leer war, noch auf dem alten "von" stand oder sonst davor läge.
     */
    function followedEndDate(start, end, lastStart) {
        if (end === '' || end === lastStart || end < start) {
            return start;
        }
        return end;
    }

    /**
     * Ein Klick auf einen Kalendertag legt einen Termin an genau diesem Tag an.
     * Ein "bis" aus einem früher abgebrochenen Formular darf daraus keinen
     * mehrtägigen Termin machen. Die Wochenansicht liefert den Tag samt
     * Uhrzeit ("2030-06-14T10:00:00+02:00"); ein Datumsfeld nimmt nur den Tag.
     */
    function prefillDay(startInput, endInput, dateStr) {
        const day = dateStr.slice(0, 10);
        startInput.value = day;
        if (endInput) {
            endInput.value = day;
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { followedEndDate: followedEndDate, prefillDay: prefillDay };
    }
    if (typeof document === 'undefined') {
        return;
    }
    root.ChorEventTimeFields = { prefillDay: prefillDay };

    document.addEventListener('DOMContentLoaded', function () {
        const startDate = document.getElementById('starts_at');
        const endDate = document.getElementById('ends_on');
        const allDay = document.getElementById('is_all_day');
        const timeFields = document.querySelector('[data-event-time-fields]');
        const endDateField = document.querySelector('[data-event-ends-on]');
        const seriesToggle = document.getElementById('repeat_event') || document.getElementById('update_series');

        if (!startDate || !endDate) {
            return;
        }

        function syncAllDay() {
            if (!allDay || !timeFields) {
                return;
            }
            timeFields.hidden = allDay.checked;
            timeFields.querySelectorAll('input[type="time"]').forEach(function (input) {
                input.required = !allDay.checked;
            });
        }

        let lastStart = startDate.value;
        startDate.addEventListener('change', function () {
            endDate.value = followedEndDate(startDate.value, endDate.value, lastStart);
            lastStart = startDate.value;
        });

        function syncSeries() {
            if (!seriesToggle || !endDateField) {
                return;
            }
            endDateField.hidden = seriesToggle.checked;
            if (seriesToggle.checked) {
                endDate.value = startDate.value;
            }
        }

        if (allDay) {
            allDay.addEventListener('change', syncAllDay);
        }
        if (seriesToggle) {
            seriesToggle.addEventListener('change', syncSeries);
        }
        syncAllDay();
        syncSeries();
    });
})(typeof window !== 'undefined' ? window : globalThis);
