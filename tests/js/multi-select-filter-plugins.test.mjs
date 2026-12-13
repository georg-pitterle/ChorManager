import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);

/**
 * Lädt ein Filter-Plugin gegen eine Attrappe der Tabellen-Engine. Die Plugins sind
 * IIFEs ohne Exporte; sie melden sich über window.ChorTableEngine an und bauen auf
 * window.ChorMultiSelectFilter auf.
 */
function loadPlugin(file, name, root = undefined) {
    const registered = {};
    const helperPath = require.resolve('../../public/js/table-plugins/multi-select-filter.js');
    delete require.cache[helperPath];
    globalThis.window = {
        ChorTableEngine: {
            registerFilterPlugin(pluginName, factory) {
                registered[pluginName] = factory;
            },
        },
    };
    globalThis.window.ChorMultiSelectFilter = require(helperPath);

    const path = require.resolve('../../public/js/table-plugins/' + file);
    delete require.cache[path];
    require(path);

    return registered[name]({ root, onPluginStateChange() {} });
}

const row = (dataset) => ({ dataset });

test('Sponsoring Zustand: mehrere Zustände sind "oder" verknüpft', () => {
    const plugin = loadPlugin('sponsors-state-plugin.js', 'sponsorState');
    plugin.setState({ sponsorState: ['requested', 'negotiating'] });
    const matches = plugin.getPredicate();

    assert.equal(matches(row({ state: 'requested' })), true);
    assert.equal(matches(row({ state: 'negotiating' })), true);
    assert.equal(matches(row({ state: 'accepted' })), false);
});

test('Sponsoring Zustand: ein gemerkter Einzelwert filtert weiter', () => {
    const plugin = loadPlugin('sponsors-state-plugin.js', 'sponsorState');
    plugin.setState({ sponsorState: 'accepted' });
    const matches = plugin.getPredicate();

    assert.equal(matches(row({ state: 'accepted' })), true);
    assert.equal(matches(row({ state: 'requested' })), false);
    assert.deepEqual(plugin.getState().sponsorState, ['accepted']);
});

test('Sponsoring Kategorie: mehrere Kategorien sind "oder" verknüpft', () => {
    const plugin = loadPlugin('sponsors-category-plugin.js', 'sponsorCategory');
    plugin.setState({ sponsorCategory: ['3', '5'] });
    const matches = plugin.getPredicate();

    assert.equal(matches(row({ category: '5' })), true);
    assert.equal(matches(row({ category: '4' })), false);
    assert.equal(matches(row({ category: '' })), false);
});

test('Sponsoring Zuständig: trifft, wenn eine der zuständigen Personen gewählt ist', () => {
    const plugin = loadPlugin('sponsors-assignee-plugin.js', 'sponsorAssignee');
    plugin.setState({ sponsorAssignee: ['none', '12'] });
    const matches = plugin.getPredicate();

    assert.equal(matches(row({ assignees: '7 12' })), true);
    assert.equal(matches(row({ assignees: 'none' })), true);
    assert.equal(matches(row({ assignees: '7' })), false);
});

test('Sponsoring Zuständig: eine gemerkte Person ohne laufende Anfrage fällt aus der Auswahl', () => {
    const options = JSON.stringify([{ value: 'none', label: 'Niemand' }, { value: '12', label: 'Clara' }]);
    const root = { getAttribute: (name) => (name === 'data-assignee-options' ? options : null) };
    const plugin = loadPlugin('sponsors-assignee-plugin.js', 'sponsorAssignee', root);
    plugin.setState({ sponsorAssignee: '99' });

    assert.deepEqual(plugin.getState(), { sponsorAssignee: [] });
    plugin.setState({ sponsorAssignee: ['99', '12'] });
    assert.deepEqual(plugin.getState(), { sponsorAssignee: ['12'] });
});
