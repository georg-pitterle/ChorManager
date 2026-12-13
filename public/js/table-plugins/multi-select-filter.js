// Mehrfachauswahl für Filter der Tabellen-Engine (table-engine.js).
// Innerhalb eines Filters gilt "oder", eine leere Auswahl heißt "alle".
// Die Auswahl steckt in einem Bootstrap-Dropdown mit Häkchen; das bleibt so
// kompakt wie das frühere Auswahlfeld und bricht die Werkzeugleiste nicht um.
(function (root) {
    'use strict';

    function normalizeValue(value) {
        return String(value === undefined || value === null ? '' : value).trim().toLowerCase();
    }

    /**
     * Die gültige Auswahl aus einem gemerkten oder gesetzten Wert. Vor der
     * Mehrfachauswahl wurde ein einzelner Wert als Zeichenkette gemerkt; er wird
     * zur Auswahl mit genau diesem Wert. Werte ohne Option fallen weg, wenn die
     * Optionen bekannt sind (allowed ist dann eine Liste, sonst null).
     */
    function normalizeSelection(value, allowed) {
        const raw = Array.isArray(value) ? value : [value];
        const allowedSet = Array.isArray(allowed) ? new Set(allowed.map(normalizeValue)) : null;
        const result = [];
        raw.forEach(function (entry) {
            const normalized = normalizeValue(entry);
            if (normalized === '' || result.indexOf(normalized) !== -1) {
                return;
            }
            if (allowedSet && !allowedSet.has(normalized)) {
                return;
            }
            result.push(normalized);
        });
        return result;
    }

    function matchesAny(selected, tokens) {
        if (!selected || selected.length === 0) {
            return true;
        }
        return (tokens || []).some(function (token) {
            return selected.indexOf(normalizeValue(token)) !== -1;
        });
    }

    function summaryText(label, selected, options) {
        if (!selected || selected.length === 0) {
            return label + ': Alle';
        }
        if (selected.length === 1) {
            const match = (options || []).find(function (option) {
                return normalizeValue(option.value) === selected[0];
            });
            return label + ': ' + (match ? match.label : selected[0]);
        }
        return label + ': ' + selected.length + ' gewählt';
    }

    function readJsonAttribute(element, attribute) {
        const raw = element && element.getAttribute ? element.getAttribute(attribute) : null;
        if (!raw) {
            return null;
        }
        try {
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : null;
        } catch (error) {
            return null;
        }
    }

    let idCounter = 0;

    /**
     * Baut das Dropdown. Gibt das Element und Funktionen zum Abgleich zurück.
     */
    function createControl(document, config, options, onChange) {
        idCounter += 1;
        const wrapper = document.createElement('div');
        wrapper.className = 'dropdown table-multi-filter';

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-secondary dropdown-toggle';
        button.setAttribute('data-bs-toggle', 'dropdown');
        button.setAttribute('data-bs-auto-close', 'outside');
        button.setAttribute('aria-expanded', 'false');
        button.setAttribute('aria-label', config.ariaLabel);

        const menu = document.createElement('div');
        menu.className = 'dropdown-menu table-multi-filter__menu';

        const boxes = [];
        options.forEach(function (option, index) {
            const id = 'table-multi-filter-' + idCounter + '-' + index;
            // Die ganze Zeile ist das Label: ein Klick irgendwo darauf setzt das Häkchen.
            const item = document.createElement('label');
            item.className = 'dropdown-item table-multi-filter__option';
            item.htmlFor = id;
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.className = 'form-check-input';
            box.id = id;
            box.value = normalizeValue(option.value);
            const text = document.createElement('span');
            text.className = 'table-multi-filter__label';
            text.textContent = option.label;
            box.addEventListener('change', onChange);
            item.appendChild(box);
            item.appendChild(text);
            menu.appendChild(item);
            boxes.push(box);
        });

        if (options.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'dropdown-item-text text-muted small mb-0';
            empty.textContent = 'Keine Auswahl vorhanden.';
            menu.appendChild(empty);
        }

        const clear = document.createElement('button');
        clear.type = 'button';
        clear.className = 'dropdown-item table-multi-filter__clear';
        clear.textContent = 'Auswahl aufheben';
        clear.addEventListener('click', function () {
            boxes.forEach(function (box) {
                box.checked = false;
            });
            onChange();
        });
        menu.appendChild(clear);

        wrapper.appendChild(button);
        wrapper.appendChild(menu);

        return {
            wrapper: wrapper,
            selected: function () {
                return boxes.filter(function (box) { return box.checked; }).map(function (box) { return box.value; });
            },
            show: function (selected) {
                boxes.forEach(function (box) {
                    box.checked = selected.indexOf(box.value) !== -1;
                });
                button.textContent = summaryText(config.label, selected, options);
                button.classList.toggle('active', selected.length > 0);
                clear.disabled = selected.length === 0;
            }
        };
    }

    /**
     * Fabrik für ein Filter-Plugin mit Mehrfachauswahl.
     *
     * config.stateKey      Schlüssel im gemerkten Zustand (wie vor der Umstellung)
     * config.label         Beschriftung, z. B. "Zustand"
     * config.ariaLabel     Bezeichnung für Screenreader
     * config.optionsAttr   Attribut am Tabellenrahmen mit [{value, label}]
     * config.rowTokens     function (row) -> Liste der Werte einer Zeile
     */
    function createPlugin(config) {
        return function (context) {
            let state = {};
            state[config.stateKey] = [];
            let control = null;

            function options() {
                const shell = context.root || (root.document && root.document.querySelector
                    ? root.document.querySelector('[' + config.optionsAttr + ']')
                    : null);
                return readJsonAttribute(shell, config.optionsAttr);
            }

            function allowedValues() {
                const list = options();
                return list ? list.map(function (option) { return option.value; }) : null;
            }

            function setSelection(value) {
                state = Object.assign({}, state);
                state[config.stateKey] = normalizeSelection(value, allowedValues());
            }

            return {
                mount: function () {
                    if (!context.pluginSlot || !root.document) {
                        return;
                    }
                    control = createControl(root.document, config, options() || [], function () {
                        setSelection(control.selected());
                        control.show(state[config.stateKey]);
                        context.onPluginStateChange();
                    });
                    context.pluginSlot.appendChild(control.wrapper);
                    control.show(state[config.stateKey]);
                },
                getPredicate: function () {
                    const selected = state[config.stateKey];
                    return function (row) {
                        return matchesAny(selected, config.rowTokens(row));
                    };
                },
                getState: function () {
                    return state;
                },
                setState: function (nextState) {
                    setSelection(nextState ? nextState[config.stateKey] : []);
                    if (control) {
                        control.show(state[config.stateKey]);
                    }
                },
                reset: function () {
                    setSelection([]);
                    if (control) {
                        control.show(state[config.stateKey]);
                    }
                }
            };
        };
    }

    const api = {
        normalizeSelection: normalizeSelection,
        matchesAny: matchesAny,
        summaryText: summaryText,
        createControl: createControl,
        createPlugin: createPlugin
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    root.ChorMultiSelectFilter = api;
})(typeof window !== 'undefined' ? window : globalThis);
