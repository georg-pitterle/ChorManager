// Dialog "Neue Liste": Das Projektfeld folgt der gewählten Stimmgruppe.
//
// Angeboten wurden bisher die Projekte aller zugänglichen Stimmgruppen, geprüft wurde beim
// Speichern aber gegen die gewählte Gruppe allein (VoiceGroupListController::chosenProjectId()).
// Wer mehrere Stimmgruppen betreut, konnte damit ein Projekt wählen, das zur Gruppe nicht
// passt: Es kam "Dieses Projekt passt nicht zur Stimmgruppe", und der eingegebene Titel war
// weg. Im ungünstigsten Fall reichte dafür die Vorauswahl des laufenden Projekts, ohne dass
// jemand das Feld angefasst hatte.
//
// Jede Option trägt deshalb in data-voice-group-ids ihre Stimmgruppen
// (VoiceGroupListQuery::voiceGroupIdsByProject()). Dieses Skript zeigt nur die Optionen der
// gewählten Gruppe und setzt die Auswahl auf "Ohne Projekt" zurück, sobald sie nicht mehr
// dazugehört. Ohne JavaScript bleibt alles wie zuvor - das Feld bietet alles an, und die
// Prüfung beim Speichern fängt es ab.
(function (root) {
    'use strict';

    // Nur positive ganze Zahlen: Ein leeres Attribut, Leerraum oder ein Rest aus einer
    // anderen Quelle soll keine Stimmgruppe erfinden.
    function parseVoiceGroupIds(raw) {
        return String(raw || '')
            .split(/\s+/)
            .map(function (part) {
                return Number.parseInt(part, 10);
            })
            .filter(function (id) {
                return Number.isInteger(id) && id > 0;
            });
    }

    /**
     * Welche Projekte zur gewählten Stimmgruppe gehören, und was aus der bisherigen
     * Auswahl wird. Eine Auswahl, die nicht dazugehört, fällt auf "Ohne Projekt" ('').
     *
     * Ohne gewählte Stimmgruppe - das Feld fehlt, wenn es nur eine gibt - bleibt beides
     * unverändert: Die Auswahl des Servers ist dann schon die dieser einen Gruppe.
     */
    function choiceState(choices, voiceGroupId, selected) {
        if (!voiceGroupId) {
            return { allowed: choices, selected: selected };
        }

        const allowed = choices.filter(function (choice) {
            return choice.voiceGroupIds.indexOf(voiceGroupId) !== -1;
        });
        const keeps = allowed.some(function (choice) {
            return choice.id === selected;
        });

        return { allowed: allowed, selected: keeps ? selected : '' };
    }

    function readChoices(select) {
        const choices = [];

        Array.prototype.forEach.call(select.options, function (option) {
            if (option.value === '') {
                return;
            }

            choices.push({
                id: option.value,
                voiceGroupIds: parseVoiceGroupIds(option.dataset.voiceGroupIds),
                option: option,
            });
        });

        return choices;
    }

    // Die Optionen werden ausgetauscht und nicht nur versteckt: Ein `hidden` an einer
    // Option halten nicht alle Browser ein, und eine versteckte Option bliebe mit der
    // Tastatur erreichbar.
    function apply(select, state, emptyOption) {
        select.replaceChildren(emptyOption);
        state.allowed.forEach(function (choice) {
            select.appendChild(choice.option);
        });
        select.value = state.selected;
    }

    function wire(document) {
        const select = document.getElementById('new-list-project');
        const groupSelect = document.getElementById('new-list-voice-group');
        if (!select) {
            return;
        }

        const emptyOption = select.querySelector('option[value=""]');
        const choices = readChoices(select);
        if (!emptyOption) {
            return;
        }

        function update() {
            const groupId = groupSelect ? Number.parseInt(groupSelect.value, 10) || 0 : 0;
            apply(select, choiceState(choices, groupId, select.value), emptyOption);
        }

        // Einmal beim Laden: Vorausgewählt ist das laufende Projekt der Gesamtauswahl, und
        // das muss nicht zur ersten Stimmgruppe gehören.
        update();

        if (groupSelect) {
            groupSelect.addEventListener('change', update);
        }
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () {
                wire(document);
            });
        } else {
            wire(document);
        }
    }

    root.ChorVoiceGroupListProjects = {
        parseVoiceGroupIds: parseVoiceGroupIds,
        choiceState: choiceState,
    };
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            parseVoiceGroupIds: parseVoiceGroupIds,
            choiceState: choiceState,
        };
    }
})(typeof window !== 'undefined' ? window : globalThis);
