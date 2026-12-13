// Filter "Zuständig" der Sponsorenübersicht, mit Mehrfachauswahl.
// Die Personen stehen am Tabellenrahmen (data-assignee-options), dazu "Niemand"
// mit dem Wert "none". Jede Zeile trägt in data-assignees die Ids aller Personen
// mit laufender Anfrage, durch Leerzeichen getrennt. Eine gemerkte Person ohne
// laufende Anfrage hat keine Option mehr und fällt aus der Auswahl, sonst bliebe
// die Liste ohne Treffer.
(function (window) {
    if (!window.ChorTableEngine || !window.ChorTableEngine.registerFilterPlugin || !window.ChorMultiSelectFilter) {
        return;
    }

    window.ChorTableEngine.registerFilterPlugin('sponsorAssignee', window.ChorMultiSelectFilter.createPlugin({
        stateKey: 'sponsorAssignee',
        label: 'Zuständig',
        ariaLabel: 'Zuständigkeit filtern',
        optionsAttr: 'data-assignee-options',
        rowTokens: function (row) {
            const raw = row && row.dataset ? String(row.dataset.assignees || '') : '';
            return raw.split(' ').filter(function (token) { return token !== ''; });
        }
    }));
})(window);
