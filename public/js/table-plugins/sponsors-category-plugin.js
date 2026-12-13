// Filter "Kategorie" der Sponsorenübersicht, mit Mehrfachauswahl.
// Die Kategorien stehen am Tabellenrahmen als Paare aus Id und Name
// (data-category-options); jede Zeile trägt die Id ihrer Kategorie in data-category.
(function (window) {
    if (!window.ChorTableEngine || !window.ChorTableEngine.registerFilterPlugin || !window.ChorMultiSelectFilter) {
        return;
    }

    window.ChorTableEngine.registerFilterPlugin('sponsorCategory', window.ChorMultiSelectFilter.createPlugin({
        stateKey: 'sponsorCategory',
        label: 'Kategorie',
        ariaLabel: 'Kategorie filtern',
        optionsAttr: 'data-category-options',
        rowTokens: function (row) {
            return [row && row.dataset ? row.dataset.category || '' : ''];
        }
    }));
})(window);
