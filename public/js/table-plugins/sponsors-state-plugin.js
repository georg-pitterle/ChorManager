// Filter "Zustand" der Sponsorenübersicht, mit Mehrfachauswahl.
// Die Zustände stehen im Template am Tabellenrahmen (data-state-options). Früher
// pflegte dieses Plugin eine eigene Kopie der Liste - sie lief mit jeder Änderung
// am Statusmodell auseinander.
(function (window) {
    if (!window.ChorTableEngine || !window.ChorTableEngine.registerFilterPlugin || !window.ChorMultiSelectFilter) {
        return;
    }

    window.ChorTableEngine.registerFilterPlugin('sponsorState', window.ChorMultiSelectFilter.createPlugin({
        stateKey: 'sponsorState',
        label: 'Zustand',
        ariaLabel: 'Zustand filtern',
        optionsAttr: 'data-state-options',
        rowTokens: function (row) {
            const dataset = row && row.dataset ? row.dataset : {};
            return [dataset.state || dataset.sortState || ''];
        }
    }));
})(window);
