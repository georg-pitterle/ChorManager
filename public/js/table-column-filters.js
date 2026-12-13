// Spaltenfilter der Tabellen-Engine (table-engine.js).
// Eine Spalte wird an ihrer Überschrift filterbar: <th data-sort-key="account" data-filter="choice">.
// Arten:
//   choice  Mehrfachauswahl; Optionen aus den Werten, die in der Tabelle vorkommen
//   date    Zeitraum "von – bis", beide Grenzen einschließlich, jede darf offen bleiben
//   amount  Betragsbereich ohne Vorzeichen, dazu "Alle / Einnahmen / Ausgaben"
// Der Wert einer Zeile steht in data-filter-<key>, sonst in data-sort-<key>. Bei choice darf
// data-filter-<key> eine JSON-Liste sein (mehrere Gruppen) und trägt die Anzeigeform.
// Der Zustand je Spalte ist ein Objekt mit genau einem Eintrag, damit der Filterzähler der
// Engine jeden Spaltenfilter einmal zählt.
(function (root) {
    'use strict';

    const NONE = ':none';
    const DATE_PATTERN = /^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/;
    const AMOUNT_KINDS = ['all', 'income', 'expense'];
    const AMOUNT_KIND_LABELS = { all: 'Alle', income: 'Einnahmen', expense: 'Ausgaben' };

    function multiSelect() {
        if (root.ChorMultiSelectFilter) {
            return root.ChorMultiSelectFilter;
        }
        if (typeof require === 'function') {
            return require('./table-plugins/multi-select-filter.js');
        }
        return null;
    }

    function normalizeValue(value) {
        return String(value === undefined || value === null ? '' : value).trim().toLowerCase();
    }

    function parseRowValues(raw) {
        const text = String(raw === undefined || raw === null ? '' : raw).trim();
        if (text === '') {
            return [];
        }
        if (text.charAt(0) === '[') {
            try {
                const parsed = JSON.parse(text);
                if (Array.isArray(parsed)) {
                    return parsed.map(function (entry) { return String(entry).trim(); })
                        .filter(function (entry) { return entry !== ''; });
                }
            } catch (error) {
                // Kein JSON: als einzelner Wert behandeln.
            }
        }
        return [text];
    }

    function rowValues(row, key) {
        if (!row || typeof row.getAttribute !== 'function') {
            return [];
        }
        const explicit = row.getAttribute('data-filter-' + key);
        if (explicit !== null && explicit !== undefined) {
            return parseRowValues(explicit);
        }
        return parseRowValues(row.getAttribute('data-sort-' + key));
    }

    function choiceOptions(valueLists, label) {
        let hasEmpty = false;
        const byValue = {};
        valueLists.forEach(function (values) {
            if (!values || values.length === 0) {
                hasEmpty = true;
                return;
            }
            values.forEach(function (value) {
                const normalized = normalizeValue(value);
                if (normalized !== '' && !byValue[normalized]) {
                    byValue[normalized] = String(value).trim();
                }
            });
        });
        const options = Object.keys(byValue)
            .map(function (value) { return { value: value, label: byValue[value] }; })
            .sort(function (a, b) { return a.label.localeCompare(b.label, 'de', { sensitivity: 'base' }); });
        if (hasEmpty) {
            options.unshift({ value: NONE, label: 'Ohne ' + label });
        }
        return options;
    }

    function matchesChoice(selected, values) {
        if (!selected || selected.length === 0) {
            return true;
        }
        const tokens = values && values.length > 0 ? values.map(normalizeValue) : [NONE];
        return tokens.some(function (token) { return selected.indexOf(token) !== -1; });
    }

    function validDate(value) {
        const text = String(value || '').trim();
        return DATE_PATTERN.test(text) ? text : '';
    }

    function parseDateRange(value) {
        const parts = String(value || '').split('..');
        return { from: validDate(parts[0]), to: validDate(parts[1]) };
    }

    function serializeDateRange(range) {
        const from = validDate(range && range.from);
        const to = validDate(range && range.to);
        return from === '' && to === '' ? '' : from + '..' + to;
    }

    function matchesDateRange(range, value) {
        if (!range || (range.from === '' && range.to === '')) {
            return true;
        }
        const date = validDate(value);
        if (date === '') {
            return false;
        }
        return (range.from === '' || date >= range.from) && (range.to === '' || date <= range.to);
    }

    function parseAmountInput(value) {
        let text = String(value === undefined || value === null ? '' : value).replace(/[\s€]/g, '');
        if (text === '') {
            return null;
        }
        // Mit Komma ist der Punkt Tausendertrenner; ohne Komma nur, wenn er volle
        // Dreiergruppen abteilt ("1.000"). Sonst gilt er als Dezimalpunkt ("100.5").
        if (text.indexOf(',') !== -1 || /^\d{1,3}(\.\d{3})+$/.test(text)) {
            text = text.replace(/\./g, '').replace(',', '.');
        }
        if (!/^\d+(\.\d+)?$/.test(text)) {
            return null;
        }
        return Number.parseFloat(text);
    }

    function parseAmountFilter(value) {
        const parts = String(value || '').split('|');
        const kind = AMOUNT_KINDS.indexOf(parts[0]) !== -1 ? parts[0] : 'all';
        return { kind: kind, min: parseAmountInput(parts[1]), max: parseAmountInput(parts[2]) };
    }

    function serializeAmountFilter(filter) {
        const kind = filter && AMOUNT_KINDS.indexOf(filter.kind) !== -1 ? filter.kind : 'all';
        const min = filter && typeof filter.min === 'number' && Number.isFinite(filter.min) ? String(filter.min) : '';
        const max = filter && typeof filter.max === 'number' && Number.isFinite(filter.max) ? String(filter.max) : '';
        return kind === 'all' && min === '' && max === '' ? '' : kind + '|' + min + '|' + max;
    }

    function matchesAmount(filter, signedAmount) {
        if (!filter || (filter.kind === 'all' && filter.min === null && filter.max === null)) {
            return true;
        }
        const amount = Number(signedAmount);
        if (!Number.isFinite(amount)) {
            return false;
        }
        if (filter.kind === 'income' && !(amount > 0)) {
            return false;
        }
        if (filter.kind === 'expense' && !(amount < 0)) {
            return false;
        }
        const absolute = Math.abs(amount);
        return (filter.min === null || absolute >= filter.min - 0.000001)
            && (filter.max === null || absolute <= filter.max + 0.000001);
    }

    function formatDate(value) {
        const parts = value.split('-');
        return parts[2] + '.' + parts[1] + '.' + parts[0];
    }

    function dateRangeSummary(label, range) {
        if (!range || (range.from === '' && range.to === '')) {
            return label + ': Alle';
        }
        if (range.to === '') {
            return label + ': ab ' + formatDate(range.from);
        }
        if (range.from === '') {
            return label + ': bis ' + formatDate(range.to);
        }
        return label + ': ' + formatDate(range.from) + ' – ' + formatDate(range.to);
    }

    function formatAmount(value) {
        return value.toLocaleString('de-DE', { maximumFractionDigits: 2 });
    }

    // Für das Eingabefeld: ohne Tausenderpunkt, damit parseAmountInput den Wert
    // unverändert zurückliest.
    function formatAmountInput(value) {
        return value.toLocaleString('de-DE', { maximumFractionDigits: 2, useGrouping: false });
    }

    function amountSummary(label, filter) {
        if (!filter || (filter.kind === 'all' && filter.min === null && filter.max === null)) {
            return label + ': Alle';
        }
        const parts = [];
        if (filter.kind !== 'all') {
            parts.push(AMOUNT_KIND_LABELS[filter.kind]);
        }
        if (filter.min !== null && filter.max !== null) {
            parts.push(formatAmount(filter.min) + '–' + formatAmount(filter.max) + ' €');
        } else if (filter.min !== null) {
            parts.push('ab ' + formatAmount(filter.min) + ' €');
        } else if (filter.max !== null) {
            parts.push('bis ' + formatAmount(filter.max) + ' €');
        }
        return label + ': ' + parts.join(', ');
    }

    let idCounter = 0;

    function element(document, tag, className, text) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    /**
     * Dropdown mit zwei Grenzen (und bei Beträgen dem Umschalter Einnahmen/Ausgaben).
     * onInput bekommt {kind, from, to} als Rohwerte der Felder.
     */
    function createRangeControl(document, config, onInput) {
        idCounter += 1;
        const prefix = 'table-range-filter-' + idCounter;
        const wrapper = element(document, 'div', 'dropdown table-multi-filter table-range-filter');
        const button = element(document, 'button', 'btn btn-sm btn-outline-secondary dropdown-toggle');
        button.type = 'button';
        button.setAttribute('data-bs-toggle', 'dropdown');
        button.setAttribute('data-bs-auto-close', 'outside');
        button.setAttribute('aria-expanded', 'false');
        button.setAttribute('aria-label', config.label + ' filtern');

        const menu = element(document, 'div', 'dropdown-menu table-multi-filter__menu table-range-filter__menu');
        const kindInputs = {};

        if (config.withKind) {
            const group = element(document, 'div', 'btn-group btn-group-sm table-range-filter__kind');
            group.setAttribute('role', 'group');
            group.setAttribute('aria-label', 'Art');
            AMOUNT_KINDS.forEach(function (kind) {
                const input = element(document, 'input', 'btn-check');
                input.type = 'radio';
                input.name = prefix + '-kind';
                input.id = prefix + '-' + kind;
                input.value = kind;
                input.addEventListener('change', emit);
                const label = element(document, 'label', 'btn btn-outline-secondary', AMOUNT_KIND_LABELS[kind]);
                label.htmlFor = input.id;
                group.appendChild(input);
                group.appendChild(label);
                kindInputs[kind] = input;
            });
            menu.appendChild(group);
        }

        const fields = element(document, 'div', 'table-range-filter__fields');
        function field(name, text) {
            const label = element(document, 'label', 'table-range-filter__field');
            label.appendChild(element(document, 'span', 'table-range-filter__caption', text));
            const input = element(document, 'input', 'form-control form-control-sm');
            input.name = prefix + '-' + name;
            if (config.inputType === 'date') {
                input.type = 'date';
            } else {
                input.type = 'text';
                input.setAttribute('inputmode', 'decimal');
                input.setAttribute('autocomplete', 'off');
                input.placeholder = '€';
            }
            input.addEventListener('input', emit);
            input.addEventListener('change', emit);
            label.appendChild(input);
            fields.appendChild(label);
            return input;
        }
        const fromInput = field('from', 'von');
        const toInput = field('to', 'bis');
        menu.appendChild(fields);

        const clear = element(document, 'button', 'dropdown-item table-multi-filter__clear', 'Auswahl aufheben');
        clear.type = 'button';
        clear.addEventListener('click', function () {
            fromInput.value = '';
            toInput.value = '';
            if (kindInputs.all) {
                kindInputs.all.checked = true;
            }
            emit();
        });
        menu.appendChild(clear);

        wrapper.appendChild(button);
        wrapper.appendChild(menu);

        function currentKind() {
            const checked = AMOUNT_KINDS.filter(function (kind) {
                return kindInputs[kind] && kindInputs[kind].checked;
            });
            return checked.length > 0 ? checked[0] : 'all';
        }

        function emit() {
            onInput({ kind: currentKind(), from: fromInput.value, to: toInput.value });
        }

        return {
            wrapper: wrapper,
            // Die Felder werden nur beim Laden und Zurücksetzen überschrieben, nicht beim
            // Tippen: sonst spränge "100," während der Eingabe auf "100".
            fill: function (values) {
                fromInput.value = values.from;
                toInput.value = values.to;
                if (kindInputs[values.kind]) {
                    kindInputs[values.kind].checked = true;
                }
            },
            show: function (summary, active) {
                button.textContent = summary;
                button.classList.toggle('active', active);
                clear.disabled = !active;
            }
        };
    }

    function headerLabel(header) {
        const explicit = header.getAttribute('data-filter-label');
        if (explicit) {
            return explicit.trim();
        }
        if (header.dataset && header.dataset.sortLabel) {
            return header.dataset.sortLabel;
        }
        return String(header.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function choiceFilter(context, key, label) {
        const helper = multiSelect();
        const options = choiceOptions(context.rows.map(function (row) { return rowValues(row, key); }), label);
        const allowed = options.map(function (option) { return option.value; });
        let values = [];
        let control = null;

        function show() {
            if (control) {
                control.show(values);
            }
        }

        return {
            mount: function () {
                if (!context.pluginSlot || !helper || !context.document) {
                    return;
                }
                control = helper.createControl(context.document, {
                    label: label,
                    ariaLabel: label + ' filtern'
                }, options, function () {
                    values = helper.normalizeSelection(control.selected(), allowed);
                    show();
                    context.onPluginStateChange();
                });
                context.pluginSlot.appendChild(control.wrapper);
                show();
            },
            getPredicate: function () {
                const selected = values;
                return function (row) { return matchesChoice(selected, rowValues(row, key)); };
            },
            getState: function () { return { values: values.slice() }; },
            setState: function (state) {
                values = helper ? helper.normalizeSelection(state && state.values ? state.values : [], allowed) : [];
                show();
            },
            reset: function () {
                values = [];
                show();
            }
        };
    }

    function rangeFilter(context, key, label, type) {
        const isAmount = type === 'amount';
        const stateKey = isAmount ? 'amount' : 'range';
        let filter = isAmount ? parseAmountFilter('') : parseDateRange('');
        let control = null;

        function summary() {
            return isAmount ? amountSummary(label, filter) : dateRangeSummary(label, filter);
        }

        function serialized() {
            return isAmount ? serializeAmountFilter(filter) : serializeDateRange(filter);
        }

        function show() {
            if (control) {
                control.show(summary(), serialized() !== '');
            }
        }

        function fill() {
            if (!control) {
                return;
            }
            control.fill(isAmount
                ? {
                    kind: filter.kind,
                    from: filter.min === null ? '' : formatAmountInput(filter.min),
                    to: filter.max === null ? '' : formatAmountInput(filter.max)
                }
                : { kind: 'all', from: filter.from, to: filter.to });
        }

        return {
            mount: function () {
                if (!context.pluginSlot || !context.document) {
                    return;
                }
                control = createRangeControl(context.document, {
                    label: label,
                    inputType: isAmount ? 'text' : 'date',
                    withKind: isAmount
                }, function (raw) {
                    filter = isAmount
                        ? { kind: raw.kind, min: parseAmountInput(raw.from), max: parseAmountInput(raw.to) }
                        : { from: validDate(raw.from), to: validDate(raw.to) };
                    show();
                    context.onPluginStateChange();
                });
                context.pluginSlot.appendChild(control.wrapper);
                fill();
                show();
            },
            getPredicate: function () {
                const current = filter;
                return function (row) {
                    const value = rowValues(row, key)[0];
                    return isAmount
                        ? matchesAmount(current, value === undefined ? NaN : Number.parseFloat(value))
                        : matchesDateRange(current, value || '');
                };
            },
            getState: function () {
                const state = {};
                state[stateKey] = serialized();
                return state;
            },
            setState: function (state) {
                const raw = state ? state[stateKey] : '';
                filter = isAmount ? parseAmountFilter(raw) : parseDateRange(raw);
                fill();
                show();
            },
            reset: function () {
                filter = isAmount ? parseAmountFilter('') : parseDateRange('');
                fill();
                show();
            }
        };
    }

    /**
     * Baut den Filter einer Spaltenüberschrift. context: header, rows, pluginSlot,
     * onPluginStateChange, document. Gibt {name, plugin} oder null zurück.
     */
    function createColumnFilter(context) {
        const header = context && context.header;
        if (!header || typeof header.getAttribute !== 'function') {
            return null;
        }
        const type = String(header.getAttribute('data-filter') || '').trim();
        const key = String(header.getAttribute('data-filter-key') || header.getAttribute('data-sort-key') || '').trim();
        if (key === '' || ['choice', 'date', 'amount'].indexOf(type) === -1) {
            return null;
        }
        const label = headerLabel(header);
        const plugin = type === 'choice'
            ? choiceFilter(context, key, label)
            : rangeFilter(context, key, label, type);
        return { name: 'column:' + key, plugin: plugin };
    }

    const api = {
        parseRowValues: parseRowValues,
        rowValues: rowValues,
        choiceOptions: choiceOptions,
        matchesChoice: matchesChoice,
        parseDateRange: parseDateRange,
        serializeDateRange: serializeDateRange,
        matchesDateRange: matchesDateRange,
        parseAmountInput: parseAmountInput,
        parseAmountFilter: parseAmountFilter,
        serializeAmountFilter: serializeAmountFilter,
        matchesAmount: matchesAmount,
        dateRangeSummary: dateRangeSummary,
        amountSummary: amountSummary,
        formatAmountInput: formatAmountInput,
        createColumnFilter: createColumnFilter
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    root.ChorTableColumnFilters = api;
})(typeof window !== 'undefined' ? window : globalThis);
