import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const filters = require('../../public/js/table-column-filters.js');

function row(attributes) {
    return { getAttribute: (name) => (name in attributes ? attributes[name] : null) };
}

test('Zeilenwert: JSON-Liste, Einzelwert und leer', () => {
    assert.deepEqual(filters.parseRowValues('["Noten","Chor"]'), ['Noten', 'Chor']);
    assert.deepEqual(filters.parseRowValues('Bankkonto'), ['Bankkonto']);
    assert.deepEqual(filters.parseRowValues(''), []);
    assert.deepEqual(filters.parseRowValues(null), []);
    assert.deepEqual(filters.parseRowValues('[]'), []);
});

test('Zeilenwert: data-filter-<key> geht vor data-sort-<key>', () => {
    assert.deepEqual(
        filters.rowValues(row({ 'data-filter-account': 'Bankkonto', 'data-sort-account': 'bankkonto' }), 'account'),
        ['Bankkonto']
    );
    assert.deepEqual(filters.rowValues(row({ 'data-sort-account': 'barkassa' }), 'account'), ['barkassa']);
    assert.deepEqual(filters.rowValues(row({}), 'account'), []);
});

test('Auswahl: Optionen aus den Zeilen, alphabetisch, ohne Doppelte, "Ohne" zuerst', () => {
    const options = filters.choiceOptions([['Noten', 'Chor'], ['chor'], [], ['Ärger'], ['Zelt']], 'Gruppe');
    assert.deepEqual(options, [
        { value: ':none', label: 'Ohne Gruppe' },
        { value: 'ärger', label: 'Ärger' },
        { value: 'chor', label: 'Chor' },
        { value: 'noten', label: 'Noten' },
        { value: 'zelt', label: 'Zelt' },
    ]);
});

test('Auswahl: ohne leere Zeilen gibt es keine Option "Ohne"', () => {
    assert.deepEqual(filters.choiceOptions([['Bankkonto'], ['Barkassa']], 'Konto').map((o) => o.value), [
        'bankkonto',
        'barkassa',
    ]);
});

test('Auswahl: Treffer bei einem der Werte, ":none" trifft leere Zeilen', () => {
    assert.equal(filters.matchesChoice([], ['Noten']), true);
    assert.equal(filters.matchesChoice(['chor'], ['Noten', 'Chor']), true);
    assert.equal(filters.matchesChoice(['chor'], ['Noten']), false);
    assert.equal(filters.matchesChoice([':none'], []), true);
    assert.equal(filters.matchesChoice([':none'], ['Noten']), false);
});

test('Datum: Bereich lesen und schreiben, ungültige Grenzen fallen weg', () => {
    assert.deepEqual(filters.parseDateRange('2027-03-01..2027-06-30'), { from: '2027-03-01', to: '2027-06-30' });
    assert.deepEqual(filters.parseDateRange('2027-03-01..'), { from: '2027-03-01', to: '' });
    assert.deepEqual(filters.parseDateRange('Unsinn..2027-13-45'), { from: '', to: '' });
    assert.deepEqual(filters.parseDateRange(undefined), { from: '', to: '' });
    assert.equal(filters.serializeDateRange({ from: '2027-03-01', to: '' }), '2027-03-01..');
    assert.equal(filters.serializeDateRange({ from: '', to: '' }), '');
});

test('Datum: beide Grenzen zählen mit, offene Grenzen begrenzen nicht', () => {
    const range = { from: '2027-03-01', to: '2027-06-30' };
    assert.equal(filters.matchesDateRange(range, '2027-03-01'), true);
    assert.equal(filters.matchesDateRange(range, '2027-06-30'), true);
    assert.equal(filters.matchesDateRange(range, '2027-02-28'), false);
    assert.equal(filters.matchesDateRange(range, '2027-07-01'), false);
    assert.equal(filters.matchesDateRange({ from: '2027-03-01', to: '' }, '2030-01-01'), true);
    assert.equal(filters.matchesDateRange({ from: '', to: '' }, ''), true);
    assert.equal(filters.matchesDateRange(range, ''), false);
});

test('Betrag: Eingabe mit Komma, Punkt und Tausenderpunkt', () => {
    assert.equal(filters.parseAmountInput('100'), 100);
    assert.equal(filters.parseAmountInput('100,5'), 100.5);
    assert.equal(filters.parseAmountInput('100.5'), 100.5);
    assert.equal(filters.parseAmountInput('1.234,56'), 1234.56);
    assert.equal(filters.parseAmountInput('1.000'), 1000);
    assert.equal(filters.parseAmountInput('12.500.000'), 12500000);
    assert.equal(filters.parseAmountInput(' 50 € '), 50);
    assert.equal(filters.parseAmountInput(''), null);
    assert.equal(filters.parseAmountInput('abc'), null);
});

test('Betrag: ein gemerkter Wert übersteht das Zurückschreiben ins Feld', () => {
    [1000, 1234.5, 100.5, 0.75, 2500000].forEach((value) => {
        const text = filters.formatAmountInput(value);
        assert.equal(filters.parseAmountInput(text), value, `${value} -> "${text}"`);
    });
    assert.equal(filters.formatAmountInput(1234.5), '1234,5');
});

test('Betrag: Filter lesen und schreiben', () => {
    assert.deepEqual(filters.parseAmountFilter('expense|100|500'), { kind: 'expense', min: 100, max: 500 });
    assert.deepEqual(filters.parseAmountFilter('all||500'), { kind: 'all', min: null, max: 500 });
    assert.deepEqual(filters.parseAmountFilter('quatsch|x|'), { kind: 'all', min: null, max: null });
    assert.equal(filters.serializeAmountFilter({ kind: 'income', min: null, max: null }), 'income||');
    assert.equal(filters.serializeAmountFilter({ kind: 'all', min: null, max: null }), '');
});

test('Betrag: Bereich ohne Vorzeichen, Einnahmen und Ausgaben getrennt', () => {
    const expenses = { kind: 'expense', min: 100, max: 500 };
    assert.equal(filters.matchesAmount(expenses, -100), true);
    assert.equal(filters.matchesAmount(expenses, -500), true);
    assert.equal(filters.matchesAmount(expenses, -99.99), false);
    assert.equal(filters.matchesAmount(expenses, 250), false);
    assert.equal(filters.matchesAmount({ kind: 'income', min: null, max: null }, 0.5), true);
    assert.equal(filters.matchesAmount({ kind: 'income', min: null, max: null }, -0.5), false);
    assert.equal(filters.matchesAmount({ kind: 'all', min: 100, max: null }, -150), true);
    assert.equal(filters.matchesAmount({ kind: 'all', min: null, max: null }, NaN), true);
});

test('Knopfbeschriftung Datum', () => {
    assert.equal(filters.dateRangeSummary('Zahldatum', { from: '', to: '' }), 'Zahldatum: Alle');
    assert.equal(
        filters.dateRangeSummary('Zahldatum', { from: '2027-03-01', to: '2027-06-30' }),
        'Zahldatum: 01.03.2027 – 30.06.2027'
    );
    assert.equal(filters.dateRangeSummary('Zahldatum', { from: '2027-03-01', to: '' }), 'Zahldatum: ab 01.03.2027');
    assert.equal(filters.dateRangeSummary('Zahldatum', { from: '', to: '2027-06-30' }), 'Zahldatum: bis 30.06.2027');
});

test('Knopfbeschriftung Betrag', () => {
    assert.equal(filters.amountSummary('Betrag', { kind: 'all', min: null, max: null }), 'Betrag: Alle');
    assert.equal(filters.amountSummary('Betrag', { kind: 'expense', min: null, max: null }), 'Betrag: Ausgaben');
    assert.equal(filters.amountSummary('Betrag', { kind: 'expense', min: 100, max: 500 }), 'Betrag: Ausgaben, 100–500 €');
    assert.equal(filters.amountSummary('Betrag', { kind: 'income', min: 1234.5, max: null }), 'Betrag: Einnahmen, ab 1.234,5 €');
    assert.equal(filters.amountSummary('Betrag', { kind: 'all', min: null, max: 50 }), 'Betrag: bis 50 €');
});

test('Gemerkter Zustand: je Spaltenfilter zählt der Filterzähler genau einen', () => {
    const { countActiveFilters } = require('../../public/js/table-engine.js');
    assert.equal(countActiveFilters({ 'column:payment_date': { range: '2027-03-01..2027-06-30' } }), 1);
    assert.equal(countActiveFilters({ 'column:amount': { amount: 'expense|100|' } }), 1);
    assert.equal(countActiveFilters({ 'column:account': { values: ['bankkonto', 'barkassa'] } }), 1);
    assert.equal(countActiveFilters({ 'column:account': { values: [] }, 'column:amount': { amount: '' } }), 0);
});

function header(attributes, text = '') {
    return { getAttribute: (name) => (name in attributes ? attributes[name] : null), dataset: {}, textContent: text };
}

function columnFilter(attributes, rows, text) {
    return filters.createColumnFilter({ header: header(attributes, text), rows, onPluginStateChange() {} });
}

test('Spaltenfilter: Name und Art aus der Überschrift, unbekannte Art ergibt keinen Filter', () => {
    assert.equal(columnFilter({ 'data-sort-key': 'account', 'data-filter': 'choice' }, [], 'Konto').name, 'column:account');
    assert.equal(columnFilter({ 'data-sort-key': 'account', 'data-filter': 'slider' }, [], 'Konto'), null);
    assert.equal(columnFilter({ 'data-filter': 'choice' }, [], 'Konto'), null);
});

test('Spaltenfilter Auswahl: gemerkte Werte ohne Option fallen weg, Treffer über alle Werte der Zeile', () => {
    const rows = [
        row({ 'data-filter-group_name': '["Noten","Chor"]' }),
        row({ 'data-filter-group_name': '["Reise"]' }),
        row({ 'data-filter-group_name': '[]' }),
    ];
    const { plugin } = columnFilter({ 'data-sort-key': 'group_name', 'data-filter': 'choice' }, rows, 'Gruppe');
    plugin.setState({ values: ['chor', ':none', 'gibt es nicht'] });
    assert.deepEqual(plugin.getState(), { values: ['chor', ':none'] });
    const predicate = plugin.getPredicate();
    assert.deepEqual(rows.map(predicate), [true, false, true]);
});

test('Spaltenfilter Datum: Zeitraum über data-sort-<key>', () => {
    const rows = [
        row({ 'data-sort-payment_date': '2027-02-28' }),
        row({ 'data-sort-payment_date': '2027-03-15' }),
        row({ 'data-sort-payment_date': '' }),
    ];
    const { plugin } = columnFilter({ 'data-sort-key': 'payment_date', 'data-filter': 'date' }, rows, 'Zahldatum');
    plugin.setState({ range: '2027-03-01..' });
    assert.deepEqual(plugin.getState(), { range: '2027-03-01..' });
    assert.deepEqual(rows.map(plugin.getPredicate()), [false, true, false]);
    plugin.reset();
    assert.deepEqual(plugin.getState(), { range: '' });
});

test('Spaltenfilter Betrag: Ausgaben ab 100 € über den Betrag mit Vorzeichen', () => {
    const rows = [
        row({ 'data-sort-amount': '-150.00' }),
        row({ 'data-sort-amount': '150.00' }),
        row({ 'data-sort-amount': '-50.00' }),
    ];
    const { plugin } = columnFilter({ 'data-sort-key': 'amount', 'data-filter': 'amount' }, rows, 'Betrag');
    plugin.setState({ amount: 'expense|100|' });
    assert.deepEqual(rows.map(plugin.getPredicate()), [true, false, false]);
});
