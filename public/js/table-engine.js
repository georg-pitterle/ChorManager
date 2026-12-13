(function (window, document) {
    const DEFAULT_PAGE_SIZE = 100;
    const filterPluginFactories = {};

    function registerFilterPlugin(name, factory) {
        if (typeof name !== 'string' || !name.trim()) {
            return;
        }
        if (typeof factory !== 'function') {
            return;
        }
        filterPluginFactories[name.trim()] = factory;
    }

    window.ChorTableEngine = window.ChorTableEngine || {};
    window.ChorTableEngine.registerFilterPlugin = registerFilterPlugin;

    function asInt(value, fallback) {
        const parsed = Number.parseInt(value, 10);
        if (!Number.isFinite(parsed) || parsed <= 0) {
            return fallback;
        }
        return parsed;
    }

    function normalizeSortDir(value) {
        return value === 'desc' ? 'desc' : 'asc';
    }

    function normalizeSortColumns(value) {
        if (!Array.isArray(value)) {
            return [];
        }

        const seen = {};
        const normalized = [];

        value.forEach(function (entry) {
            if (!entry || typeof entry.key !== 'string') {
                return;
            }

            const key = entry.key.trim();
            if (!key || seen[key] || normalized.length >= 3) {
                return;
            }

            seen[key] = true;
            normalized.push({
                key: key,
                dir: normalizeSortDir(entry.dir)
            });
        });

        return normalized;
    }

    function getPrimarySort(sortColumns) {
        if (Array.isArray(sortColumns) && sortColumns.length > 0) {
            return sortColumns[0];
        }

        return null;
    }

    function normalizeMode(value) {
        if (value === 'auto' || value === 'cards' || value === 'table') {
            return value;
        }
        return 'auto';
    }

    function readAutoCardsMaxWidth(container) {
        if (!container || !container.dataset) {
            return null;
        }

        const value = Number.parseInt(container.dataset.autoCardsMaxWidth || '', 10);
        if (!Number.isFinite(value) || value <= 0) {
            return null;
        }

        return value;
    }

    function resolveAutoView(overflowDelta) {
        return overflowDelta > 0 ? 'cards' : 'table';
    }

    window.ChorTableEngine.resolveAutoView = resolveAutoView;

    function resolveAvailableWidth(elementWidth) {
        const viewportWidth = document && document.documentElement && document.documentElement.clientWidth
            ? document.documentElement.clientWidth
            : 0;

        if (elementWidth <= 0) {
            return viewportWidth;
        }

        if (viewportWidth <= 0) {
            return elementWidth;
        }

        return Math.min(elementWidth, viewportWidth);
    }

    window.ChorTableEngine.resolveAvailableWidth = resolveAvailableWidth;

    function createDefaultState(container) {
        const defaultPageSize = asInt(container.dataset.defaultPageSize, DEFAULT_PAGE_SIZE);
        const defaultSortKey = typeof container.dataset.defaultSortKey === 'string'
            ? container.dataset.defaultSortKey.trim()
            : '';
        const defaultSortDir = normalizeSortDir(container.dataset.defaultSortDir);
        const sortColumns = defaultSortKey
            ? [{ key: defaultSortKey, dir: defaultSortDir }]
            : [];
        return {
            page: 1,
            pageSize: defaultPageSize,
            searchQuery: '',
            sortColumns: sortColumns,
            sortKey: defaultSortKey,
            sortDir: defaultSortDir,
            pluginFilters: {}
        };
    }

    function getAllowedPageSizes(pageSizeSelect, defaultPageSize) {
        const allowed = [];

        if (pageSizeSelect && pageSizeSelect.options && pageSizeSelect.options.length > 0) {
            for (let i = 0; i < pageSizeSelect.options.length; i += 1) {
                const option = pageSizeSelect.options[i];
                const value = asInt(option && option.value, 0);
                if (value > 0 && !allowed.includes(value)) {
                    allowed.push(value);
                }
            }
        }

        if (defaultPageSize > 0 && !allowed.includes(defaultPageSize)) {
            allowed.push(defaultPageSize);
        }

        if (allowed.length === 0) {
            allowed.push(DEFAULT_PAGE_SIZE);
        }

        return allowed;
    }

    function normalizePageSize(value, allowedPageSizes, fallback) {
        const parsed = asInt(value, fallback);
        if (allowedPageSizes.includes(parsed)) {
            return parsed;
        }

        if (allowedPageSizes.includes(fallback)) {
            return fallback;
        }

        return allowedPageSizes[0] || fallback;
    }

    function createState(container, persistedState, allowedPageSizes) {
        const defaults = createDefaultState(container);
        const safe = persistedState && typeof persistedState === 'object' ? persistedState : {};
        const pluginFilters = safe.pluginFilters && typeof safe.pluginFilters === 'object' && !Array.isArray(safe.pluginFilters)
            ? safe.pluginFilters
            : {};
        let sortColumns = [];

        if (Array.isArray(safe.sortColumns)) {
            sortColumns = normalizeSortColumns(safe.sortColumns);
        } else if (typeof safe.sortKey === 'string' && safe.sortKey.trim()) {
            sortColumns = normalizeSortColumns([{ key: safe.sortKey.trim(), dir: safe.sortDir }]);
        } else {
            sortColumns = normalizeSortColumns(defaults.sortColumns);
        }

        const primarySort = getPrimarySort(sortColumns);

        return {
            page: asInt(safe.page, defaults.page),
            pageSize: normalizePageSize(safe.pageSize, allowedPageSizes, defaults.pageSize),
            searchQuery: typeof safe.searchQuery === 'string' ? safe.searchQuery : defaults.searchQuery,
            sortColumns: sortColumns,
            sortKey: primarySort ? primarySort.key : '',
            sortDir: primarySort ? primarySort.dir : defaults.sortDir,
            pluginFilters: pluginFilters
        };
    }

    function normalizeText(value) {
        return String(value || '').trim().toLowerCase();
    }

    // Die Eingabe bleibt im Feld unverändert; nur der Vergleich normalisiert. Mehrere Wörter
    // gelten als UND-Suche, damit „Vorname Nachname“ in beliebiger Reihenfolge trifft.
    function parseSearchTokens(query) {
        return normalizeText(query).split(/\s+/).filter(Boolean);
    }

    function textMatchesQuery(text, query) {
        const tokens = parseSearchTokens(query);
        if (tokens.length === 0) {
            return true;
        }
        const haystack = normalizeText(text);
        return tokens.every(function (token) {
            return haystack.includes(token);
        });
    }

    // Steuerelemente (Zeilenaktionen, Menüs) gehören nicht zum durchsuchbaren Inhalt: Sonst
    // trifft „bearbeiten“ jede Zeile.
    const SEARCH_IGNORED_SELECTOR = 'button, .btn, .dropdown-menu, form, [data-search-ignore]';
    const rowSearchTextCache = typeof WeakMap === 'function' ? new WeakMap() : null;

    function getRowSearchText(row) {
        if (rowSearchTextCache && rowSearchTextCache.has(row)) {
            return rowSearchTextCache.get(row);
        }

        let text = String(row.textContent || '');
        if (typeof row.cloneNode === 'function') {
            const clone = row.cloneNode(true);
            clone.querySelectorAll(SEARCH_IGNORED_SELECTOR).forEach(function (node) {
                node.remove();
            });
            text = String(clone.textContent || '');
        }

        if (rowSearchTextCache) {
            rowSearchTextCache.set(row, text);
        }
        return text;
    }

    function matchesSearch(row, query) {
        if (parseSearchTokens(query).length === 0) {
            return true;
        }
        return textMatchesQuery(getRowSearchText(row), query);
    }

    // Server-seitiger Leerzustand: eine einzelne gedämpfte Zelle über alle Spalten.
    function isPlaceholderRow(row) {
        const cells = row && row.children ? Array.from(row.children) : [];
        if (cells.length !== 1) {
            return false;
        }
        const cell = cells[0];
        return cell.colSpan > 1
            && cell.classList
            && typeof cell.classList.contains === 'function'
            && cell.classList.contains('text-muted');
    }

    // Zellen ohne Inhalt: nichts oder nur ein Strich als Platzhalter.
    function isEmptyCellText(text) {
        return /^[\s\-\u2013\u2014]*$/.test(String(text || ''));
    }

    // Eine Tabelle darf ihre Einträge beim Namen nennen ("81 Mitglieder"). Nur wenn
    // alle drei Formen da sind - Einzahl, Mehrzahl und der Dativ für "12 von 81 …" -,
    // sonst bliebe ein halbdeutscher Satz stehen.
    function formatResultCount(matching, total, nouns) {
        const named = nouns && nouns.one && nouns.many && nouns.of;
        const one = named ? nouns.one : 'Eintrag';
        const many = named ? nouns.many : 'Einträge';
        const of = named ? nouns.of : 'Einträgen';
        if (matching === total) {
            return total + ' ' + (total === 1 ? one : many);
        }
        return matching + ' von ' + total + ' ' + of;
    }

    // Anzahl belegter Filterwerte über alle Plugins; zeigt am Telefon „Filter (n)“.
    function countActiveFilters(pluginFilters) {
        if (!pluginFilters || typeof pluginFilters !== 'object') {
            return 0;
        }
        return Object.keys(pluginFilters).reduce(function (sum, pluginName) {
            const value = pluginFilters[pluginName];
            if (value && typeof value === 'object') {
                // Wahr/Falsch ist ein Ansichtsschalter (etwa "nach Stimme gruppieren"),
                // kein Filter: er ändert die Darstellung, nicht die Treffermenge.
                return sum + Object.keys(value).filter(function (key) {
                    return typeof value[key] !== 'boolean' && normalizeText(value[key]) !== '';
                }).length;
            }
            return sum + (normalizeText(value) !== '' ? 1 : 0);
        }, 0);
    }

    function shouldShowPageControls(totalPages) {
        return totalPages > 1;
    }

    window.ChorTableEngine.isEmptyCellText = isEmptyCellText;
    window.ChorTableEngine.countActiveFilters = countActiveFilters;
    window.ChorTableEngine.shouldShowPageControls = shouldShowPageControls;
    window.ChorTableEngine.parseSearchTokens = parseSearchTokens;
    window.ChorTableEngine.textMatchesQuery = textMatchesQuery;
    window.ChorTableEngine.isPlaceholderRow = isPlaceholderRow;
    window.ChorTableEngine.formatResultCount = formatResultCount;

    function matchesPluginFilters(row, pluginFilters) {
        const keys = Object.keys(pluginFilters || {});
        if (keys.length === 0) {
            return true;
        }

        const rowDataset = row && row.dataset ? row.dataset : {};
        return keys.every(function (key) {
            const rawValue = pluginFilters[key];
            if (rawValue && typeof rawValue === 'object') {
                return true;
            }

            const expected = normalizeText(rawValue);
            if (!expected) {
                return true;
            }
            return normalizeText(rowDataset[key]) === expected;
        });
    }

    function parsePluginNames(value) {
        if (typeof value !== 'string' || !value.trim()) {
            return [];
        }

        const seen = {};
        return value
            .split(',')
            .map(function (name) { return name.trim(); })
            .filter(function (name) {
                if (!name || seen[name]) {
                    return false;
                }
                seen[name] = true;
                return true;
            });
    }

    function getRowSortValue(row, sortKey, sortColumnIndexes) {
        if (!sortKey) {
            return normalizeText(row.textContent);
        }

        const dataKey = 'sort' + sortKey.charAt(0).toUpperCase() + sortKey.slice(1);
        if (row && row.dataset && Object.prototype.hasOwnProperty.call(row.dataset, dataKey)) {
            return normalizeText(row.dataset[dataKey]);
        }

        if (row && typeof row.querySelectorAll === 'function') {
            const cells = row.querySelectorAll('td');
            for (let i = 0; i < cells.length; i += 1) {
                const cell = cells[i];
                if (cell && cell.dataset && cell.dataset.sortKey === sortKey) {
                    if (cell.dataset.sortValue) {
                        return normalizeText(cell.dataset.sortValue);
                    }
                    return normalizeText(cell.textContent);
                }
            }

            const cellIndex = sortColumnIndexes && Object.prototype.hasOwnProperty.call(sortColumnIndexes, sortKey)
                ? sortColumnIndexes[sortKey]
                : -1;

            if (cellIndex >= 0 && cells[cellIndex]) {
                return normalizeText(cells[cellIndex].textContent);
            }
        }

        return normalizeText(row.textContent);
    }

    function sortRows(rows, sortColumns, sortColumnIndexes) {
        if (!Array.isArray(sortColumns) || sortColumns.length === 0) {
            return rows.slice();
        }

        const sorted = rows.slice().sort(function (a, b) {
            for (let i = 0; i < sortColumns.length; i += 1) {
                const sortSpec = sortColumns[i];
                const aValue = getRowSortValue(a, sortSpec.key, sortColumnIndexes);
                const bValue = getRowSortValue(b, sortSpec.key, sortColumnIndexes);
                const numericA = Number(aValue);
                const numericB = Number(bValue);
                let result = 0;

                if (!Number.isNaN(numericA) && !Number.isNaN(numericB)) {
                    result = numericA - numericB;
                } else {
                    result = aValue.localeCompare(bValue, 'de', { numeric: true, sensitivity: 'base' });
                }

                if (result !== 0) {
                    return sortSpec.dir === 'desc' ? -result : result;
                }
            }

            return 0;
        });

        return sorted;
    }

    function initTable(container) {
        const table = container.querySelector('table');
        if (!table) {
            return;
        }

        const tableId = container.dataset.tableId || table.id || 'table';
        let prefs = window.ChorTablePrefs ? window.ChorTablePrefs.read(tableId) : {};
        const modeButtons = container.querySelectorAll('[data-table-mode], [data-table-view]');
        const sortButtons = container.querySelectorAll('th[data-sort-key]');
        const sortColumnIndexes = {};
        const rows = Array.from(table.querySelectorAll('tbody tr')).filter(function (row) {
            return !isPlaceholderRow(row);
        });
        const searchInput = container.querySelector('[data-table-search]');
        const resetButton = container.querySelector('[data-table-reset]');
        const sortToggleButton = container.querySelector('[data-table-sort-toggle]');
        const sortCurrentList = container.querySelector('[data-table-sort-current]');
        const sortAvailableList = container.querySelector('[data-table-sort-available]');
        const sortEmptyState = container.querySelector('[data-table-sort-empty]');
        const sortAvailableSection = container.querySelector('[data-table-sort-available-section]');
        const sortDivider = container.querySelector('[data-table-sort-divider]');
        const sortClearButton = container.querySelector('[data-table-sort-clear]');
        const pageSizeSelect = container.querySelector('[data-table-page-size]');
        const pagePrevButton = container.querySelector('[data-table-page-prev]');
        const pageNextButton = container.querySelector('[data-table-page-next]');
        const pageLabel = container.querySelector('[data-table-page-label]');
        const pluginSlot = container.querySelector('[data-table-plugin-slot]');
        const resultCountLabel = container.querySelector('[data-table-result-count]');
        const filterClearButton = container.querySelector('[data-table-filter-clear]');
        const filterToggleButton = container.querySelector('[data-table-filter-toggle]');
        const tbody = typeof table.querySelector === 'function' ? table.querySelector('tbody') : null;
        let noResultsRow = null;
        let bottomPager = null;
        let noResultsMessage = null;
        const defaults = createDefaultState(container);
        const allowedPageSizes = getAllowedPageSizes(pageSizeSelect, defaults.pageSize);
        const requestedPluginNames = parsePluginNames(container.dataset.tablePlugins);
        const plugins = [];
        let mode = normalizeMode(prefs.viewOverride || prefs.view || container.dataset.defaultView || 'auto');
        let state = createState(container, prefs.state, allowedPageSizes);
        let lastStableTableWidth = 0;

        if (rows.length > 0) {
            bottomPager = buildBottomPager();
        }

        // Leere Werte markieren; in der Kartenansicht blendet das CSS sie aus.
        rows.forEach(function (row) {
            if (typeof row.querySelectorAll !== 'function') {
                return;
            }
            row.querySelectorAll('td').forEach(function (cell) {
                const isPlainValue = !cell.children || cell.children.length === 0;
                if (isPlainValue && !cell.hasAttribute('colspan') && isEmptyCellText(cell.textContent)) {
                    cell.setAttribute('data-card-empty', '');
                }
            });
        });

        if (filterToggleButton && pluginSlot && typeof filterToggleButton.addEventListener === 'function') {
            filterToggleButton.addEventListener('click', function () {
                const isOpen = pluginSlot.classList.toggle('is-open');
                filterToggleButton.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            });
        }

        if (tbody && rows.length > 0) {
            const headerCellCount = table.querySelectorAll('thead th').length;
            const resetLink = document.createElement('button');
            resetLink.type = 'button';
            resetLink.className = 'btn btn-link p-0 align-baseline';
            resetLink.textContent = 'Filter zurücksetzen';
            resetLink.addEventListener('click', clearFilters);

            noResultsMessage = document.createElement('span');
            const cell = document.createElement('td');
            cell.colSpan = Math.max(1, headerCellCount);
            cell.className = 'table-no-results__cell text-muted';
            cell.appendChild(noResultsMessage);
            cell.appendChild(resetLink);

            noResultsRow = document.createElement('tr');
            noResultsRow.className = 'table-no-results';
            noResultsRow.hidden = true;
            noResultsRow.appendChild(cell);
            tbody.appendChild(noResultsRow);
        }

        sortButtons.forEach(function (header, sortableIndex) {
            const key = header && header.dataset ? header.dataset.sortKey : '';
            if (!key) {
                return;
            }

            sortColumnIndexes[key] = Number.isInteger(header.cellIndex) ? header.cellIndex : sortableIndex;
            if (header.dataset && !header.dataset.sortLabel) {
                header.dataset.sortLabel = String(header.textContent || '').replace(/\s+/g, ' ').trim() || key;
            }
        });

        if (!table.id) {
            table.id = tableId;
        }

        function linkPaginationControl(control) {
            if (control && typeof control.setAttribute === 'function') {
                control.setAttribute('aria-controls', table.id);
            }
        }

        linkPaginationControl(pageSizeSelect);
        linkPaginationControl(pagePrevButton);
        linkPaginationControl(pageNextButton);

        function persistState() {
            if (!window.ChorTablePrefs) {
                return;
            }
            const persistedState = Object.assign({}, state, {
                sortColumns: normalizeSortColumns(state.sortColumns)
            });
            delete persistedState.sortKey;
            delete persistedState.sortDir;

            const nextPrefs = Object.assign({}, prefs, { state: persistedState });
            window.ChorTablePrefs.write(tableId, nextPrefs);
            prefs = nextPrefs;
        }

        function setSortColumns(nextSortColumns) {
            const normalizedColumns = normalizeSortColumns(nextSortColumns);
            const primarySort = getPrimarySort(normalizedColumns);

            state.sortColumns = normalizedColumns;
            state.sortKey = primarySort ? primarySort.key : '';
            state.sortDir = primarySort ? primarySort.dir : defaults.sortDir;
        }

        setSortColumns(state.sortColumns);

        function clearElement(element) {
            if (!element) {
                return;
            }

            if (typeof element.replaceChildren === 'function') {
                element.replaceChildren();
                return;
            }

            if (typeof element.innerHTML === 'string') {
                element.innerHTML = '';
                return;
            }

            if (Array.isArray(element.children)) {
                element.children.length = 0;
            }
        }

        function getSortLabel(sortKey) {
            for (let i = 0; i < sortButtons.length; i += 1) {
                const header = sortButtons[i];
                if (header && header.dataset && header.dataset.sortKey === sortKey) {
                    return header.dataset.sortLabel || sortKey;
                }
            }

            return sortKey;
        }

        function updateSortPanel() {
            if (!sortCurrentList || !sortAvailableList) {
                return;
            }

            clearElement(sortCurrentList);
            clearElement(sortAvailableList);

            state.sortColumns.forEach(function (sortSpec, index) {
                const row = document.createElement('div');
                row.className = 'table-sort-panel-row';

                const toggleButton = document.createElement('button');
                toggleButton.type = 'button';
                toggleButton.className = 'btn btn-sm btn-outline-secondary table-sort-panel-main';
                const orderBadge = document.createElement('span');
                orderBadge.className = 'table-sort-order-badge';
                orderBadge.textContent = String(index + 1);
                const labelSpan = document.createElement('span');
                labelSpan.className = 'table-sort-panel-label';
                labelSpan.textContent = getSortLabel(sortSpec.key);
                const dirIcon = document.createElement('i');
                dirIcon.className = 'bi ' + (sortSpec.dir === 'desc' ? 'bi-arrow-down' : 'bi-arrow-up');
                toggleButton.appendChild(orderBadge);
                toggleButton.appendChild(labelSpan);
                toggleButton.appendChild(dirIcon);
                toggleButton.addEventListener('click', function () {
                    const nextSortColumns = normalizeSortColumns(state.sortColumns);
                    nextSortColumns[index] = {
                        key: sortSpec.key,
                        dir: sortSpec.dir === 'desc' ? 'asc' : 'desc'
                    };
                    setSortColumns(nextSortColumns);
                    state.page = 1;
                    applyAndPersist();
                });

                const removeButton = document.createElement('button');
                removeButton.type = 'button';
                removeButton.className = 'btn btn-sm btn-outline-danger table-sort-panel-remove';
                removeButton.innerHTML = '<i class="bi bi-x-lg"></i>';
                removeButton.setAttribute('aria-label', getSortLabel(sortSpec.key) + ' aus Sortierung entfernen');
                removeButton.addEventListener('click', function () {
                    const nextSortColumns = normalizeSortColumns(state.sortColumns).filter(function (_entry, entryIndex) {
                        return entryIndex !== index;
                    });
                    setSortColumns(nextSortColumns);
                    state.page = 1;
                    applyAndPersist();
                });

                row.appendChild(toggleButton);
                row.appendChild(removeButton);
                sortCurrentList.appendChild(row);
            });

            sortButtons.forEach(function (header) {
                const key = header && header.dataset ? header.dataset.sortKey : '';
                if (!key || state.sortColumns.length >= 3) {
                    return;
                }

                const alreadyActive = state.sortColumns.some(function (sortSpec) {
                    return sortSpec.key === key;
                });

                if (alreadyActive) {
                    return;
                }

                const addButton = document.createElement('button');
                addButton.type = 'button';
                addButton.className = 'btn btn-sm btn-outline-secondary table-sort-panel-add';
                addButton.textContent = getSortLabel(key);
                addButton.addEventListener('click', function () {
                    const nextSortColumns = normalizeSortColumns(state.sortColumns.concat([{ key: key, dir: 'asc' }]));
                    setSortColumns(nextSortColumns);
                    state.page = 1;
                    applyAndPersist();
                });
                sortAvailableList.appendChild(addButton);
            });

            if (sortToggleButton) {
                sortToggleButton.disabled = sortButtons.length === 0;
            }
            if (sortClearButton) {
                sortClearButton.disabled = state.sortColumns.length === 0;
            }
            if (sortEmptyState) {
                sortEmptyState.hidden = state.sortColumns.length > 0;
            }
            if (sortAvailableSection) {
                sortAvailableSection.hidden = !sortAvailableList.firstChild;
            }
            if (sortDivider) {
                sortDivider.hidden = state.sortColumns.length === 0 && !sortAvailableList.firstChild;
            }
        }

        function matchCell(row, key, value) {
            const expected = normalizeText(value);
            if (!expected) {
                return true;
            }

            const rowDataset = row && row.dataset ? row.dataset : {};
            return normalizeText(rowDataset[key]) === expected;
        }

        function createSelectGroup(definitions) {
            const root = document.createElement('div');
            root.className = 'd-flex gap-2 align-items-center flex-wrap';
            const selects = {};
            let onChangeHandler = function () { };

            (definitions || []).forEach(function (definition) {
                if (!definition || typeof definition.key !== 'string') {
                    return;
                }

                const key = definition.key;
                const labelText = typeof definition.label === 'string' && definition.label.trim() ? definition.label : key;
                const values = [];
                const seen = {};

                rows.forEach(function (row) {
                    const rowValue = row && row.dataset ? normalizeText(row.dataset[key]) : '';
                    if (!rowValue || seen[rowValue]) {
                        return;
                    }
                    seen[rowValue] = true;
                    values.push(rowValue);
                });

                values.sort(function (a, b) {
                    return a.localeCompare(b, 'de', { sensitivity: 'base' });
                });

                const group = document.createElement('label');
                group.className = 'd-flex align-items-center gap-1 small';
                group.textContent = labelText;

                const select = document.createElement('select');
                select.className = 'form-select form-select-sm';
                select.setAttribute('aria-label', labelText + ' filtern');

                const allOption = document.createElement('option');
                allOption.value = '';
                allOption.textContent = 'Alle';
                select.appendChild(allOption);

                values.forEach(function (optionValue) {
                    const option = document.createElement('option');
                    option.value = optionValue;
                    option.textContent = optionValue;
                    select.appendChild(option);
                });

                select.addEventListener('change', function () {
                    onChangeHandler(readState());
                });

                selects[key] = select;
                group.appendChild(select);
                root.appendChild(group);
            });

            function readState() {
                const nextState = {};
                Object.keys(selects).forEach(function (key) {
                    nextState[key] = normalizeText(selects[key].value);
                });
                return nextState;
            }

            return {
                root: root,
                onChange: function (handler) {
                    onChangeHandler = typeof handler === 'function' ? handler : function () { };
                },
                reset: function () {
                    Object.keys(selects).forEach(function (key) {
                        selects[key].value = '';
                    });
                }
            };
        }

        function syncPluginStateIntoTableState() {
            const nextPluginFilters = {};
            plugins.forEach(function (entry) {
                if (typeof entry.plugin.getState === 'function') {
                    nextPluginFilters[entry.name] = entry.plugin.getState();
                }
            });
            state.pluginFilters = nextPluginFilters;
        }

        function onPluginStateChange() {
            state.page = 1;
            syncPluginStateIntoTableState();
            applyAndPersist();
        }

        function instantiatePlugins() {
            requestedPluginNames.forEach(function (name) {
                const factory = filterPluginFactories[name];
                if (typeof factory !== 'function') {
                    return;
                }

                const plugin = factory({
                    // Der Tabellenrahmen selbst: Plugins lesen ihre Konfiguration
                    // aus dessen data-Attributen, statt eigene Kopien zu pflegen.
                    root: container,
                    pluginSlot: pluginSlot,
                    // Platz im Menü "Ansicht" für Plugins, die nur die Darstellung
                    // ändern (etwa das Gruppieren) und nicht zwischen die Filter gehören.
                    viewSlot: container.querySelector('[data-table-view-slot]'),
                    onPluginStateChange: onPluginStateChange,
                    matchCell: matchCell,
                    createSelectGroup: createSelectGroup
                });

                addPlugin(name, plugin);
            });

            // Spaltenfilter: an der Überschrift erklärt (data-filter), gebaut von
            // table-column-filters.js. Sie stehen hinter den Plugins der Seite.
            const columnFilters = window.ChorTableColumnFilters;
            if (columnFilters && typeof columnFilters.createColumnFilter === 'function'
                && typeof table.querySelectorAll === 'function') {
                Array.from(table.querySelectorAll('thead th[data-filter]')).forEach(function (header) {
                    const entry = columnFilters.createColumnFilter({
                        header: header,
                        rows: rows,
                        document: document,
                        pluginSlot: pluginSlot,
                        onPluginStateChange: onPluginStateChange
                    });
                    if (entry) {
                        addPlugin(entry.name, entry.plugin);
                    }
                });
            }

            syncPluginStateIntoTableState();
        }

        function addPlugin(name, plugin) {
            if (!plugin || typeof plugin !== 'object') {
                return;
            }

            if (typeof plugin.setState === 'function') {
                const persistedPluginState = state.pluginFilters && typeof state.pluginFilters === 'object'
                    ? state.pluginFilters[name]
                    : null;
                plugin.setState(persistedPluginState && typeof persistedPluginState === 'object' ? persistedPluginState : {});
            }

            if (pluginSlot && typeof plugin.mount === 'function') {
                plugin.mount();
            }

            plugins.push({ name: name, plugin: plugin });
        }

        function syncToolbarState(totalPages) {
            if (searchInput) {
                if (searchInput.value !== state.searchQuery) {
                    searchInput.value = state.searchQuery;
                }
                searchInput.disabled = false;
            }

            if (resetButton) {
                resetButton.disabled = false;
            }

            if (pageSizeSelect) {
                pageSizeSelect.value = String(state.pageSize);
                pageSizeSelect.disabled = false;
            }

            if (sortToggleButton) {
                sortToggleButton.disabled = sortButtons.length === 0;
            }

            const showPageControls = shouldShowPageControls(totalPages);

            if (pagePrevButton) {
                pagePrevButton.disabled = state.page <= 1;
                pagePrevButton.hidden = !showPageControls;
            }

            if (pageNextButton) {
                pageNextButton.disabled = state.page >= totalPages;
                pageNextButton.hidden = !showPageControls;
            }

            if (pageLabel) {
                pageLabel.textContent = 'Seite ' + state.page + ' / ' + totalPages;
                pageLabel.hidden = !showPageControls;
            }

            if (pageSizeSelect) {
                // Die Auswahl bleibt, solange es überhaupt mehr Zeilen als die kleinste Seitengröße gibt;
                // sie springt also nicht weg, während man filtert.
                pageSizeSelect.hidden = rows.length <= Math.min.apply(null, allowedPageSizes);
            }

            syncBottomPager(totalPages, showPageControls);
        }

        function syncSortHeaders() {
            sortButtons.forEach(function (header) {
                const key = header.dataset.sortKey;
                const activeIndex = state.sortColumns.findIndex(function (sortSpec) {
                    return sortSpec.key === key;
                });
                const activeSort = activeIndex >= 0 ? state.sortColumns[activeIndex] : null;

                let icon = header._teSortIcon || null;
                if (typeof header.querySelector === 'function') {
                    icon = header.querySelector('.te-sort-icon');
                }

                if (!icon && typeof header.appendChild === 'function') {
                    icon = document.createElement('span');
                    icon.setAttribute('aria-hidden', 'true');
                    header._teSortIcon = icon;
                    header.appendChild(icon);
                }

                if (icon) {
                    if (activeSort) {
                        icon.className = 'te-sort-icon te-sort-active ms-1';
                        icon.innerHTML = '<span class="te-sort-order">' + (activeIndex + 1) + '</span>'
                            + '<i class="bi ' + (activeSort.dir === 'desc' ? 'bi-arrow-down' : 'bi-arrow-up') + '"></i>';
                        if (typeof header.setAttribute === 'function') {
                            header.setAttribute('aria-sort', activeIndex === 0
                                ? (activeSort.dir === 'desc' ? 'descending' : 'ascending')
                                : 'other');
                        }
                    } else {
                        icon.className = 'te-sort-icon te-sort-inactive ms-1';
                        icon.innerHTML = '<i class="bi bi-arrow-down-up"></i>';
                        if (typeof header.setAttribute === 'function') {
                            header.setAttribute('aria-sort', 'none');
                        }
                    }
                }
            });
        }

        function syncRowOrder(sortedRows, filteredRows) {
            if (!table || typeof table.querySelector !== 'function') {
                return;
            }

            const tbody = table.querySelector('tbody');
            if (!tbody || typeof tbody.appendChild !== 'function') {
                return;
            }

            const orderedRows = sortedRows.slice();

            rows.forEach(function (row) {
                if (!filteredRows.includes(row)) {
                    orderedRows.push(row);
                }
            });

            orderedRows.forEach(function (row) {
                tbody.appendChild(row);
            });

            // Die Keine-Treffer-Zeile bleibt am Ende, damit sie die Zebrastreifen nicht verschiebt.
            if (noResultsRow) {
                tbody.appendChild(noResultsRow);
            }
        }

        function applyRows() {
            const pluginPredicates = plugins
                .map(function (entry) {
                    if (typeof entry.plugin.getPredicate !== 'function') {
                        return null;
                    }
                    const predicate = entry.plugin.getPredicate();
                    return typeof predicate === 'function' ? predicate : null;
                })
                .filter(function (predicate) { return predicate !== null; });

            syncSortHeaders();

            const filteredRows = rows.filter(function (row) {
                return matchesSearch(row, state.searchQuery)
                    && matchesPluginFilters(row, state.pluginFilters)
                    && pluginPredicates.every(function (predicate) { return predicate(row); });
            });
            const sortedRows = sortRows(filteredRows, state.sortColumns, sortColumnIndexes);
            const totalPages = Math.max(1, Math.ceil(sortedRows.length / state.pageSize));
            state.page = Math.min(Math.max(1, state.page), totalPages);
            syncRowOrder(sortedRows, filteredRows);

            const start = (state.page - 1) * state.pageSize;
            const end = start + state.pageSize;
            const visibleRows = new Set(sortedRows.slice(start, end));

            rows.forEach(function (row) {
                row.hidden = !visibleRows.has(row);
            });

            syncToolbarState(totalPages);
            syncResultFeedback(sortedRows.length);

            // Expose the resolved filter/pagination result so external scripts (e.g. the
            // bulk-select logic in users.js) can act on the *filtered* set across pages -
            // row.hidden alone conflates "filtered out" with "on another page".
            const appliedDetail = {
                filteredRows: sortedRows,
                visibleRows: Array.from(visibleRows),
                page: state.page,
                totalPages: totalPages,
                pageSize: state.pageSize
            };
            container.chorTableLastApplied = appliedDetail;
            if (typeof container.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
                container.dispatchEvent(new CustomEvent('chor-table:applied', { detail: appliedDetail }));
            }
        }

        function resetPlugins() {
            plugins.forEach(function (entry) {
                if (typeof entry.plugin.reset === 'function') {
                    entry.plugin.reset();
                }
                if (typeof entry.plugin.setState === 'function') {
                    const pluginState = state.pluginFilters && typeof state.pluginFilters === 'object'
                        ? state.pluginFilters[entry.name]
                        : null;
                    entry.plugin.setState(pluginState && typeof pluginState === 'object' ? pluginState : {});
                }
            });
            syncPluginStateIntoTableState();
        }

        // Nur Suche und Filter zurücknehmen; Sortierung, Seitengröße und Ansicht bleiben.
        function clearFilters() {
            state.searchQuery = '';
            state.pluginFilters = {};
            state.page = 1;
            resetPlugins();
            applyAndPersist();
        }

        // Zweite Blätterleiste unter der Tabelle: Nach 100 Zeilen muss man nicht zurückscrollen.
        function buildBottomPager() {
            if (!pagePrevButton || !pageNextButton || !document || typeof document.createElement !== 'function') {
                return null;
            }
            const host = typeof table.closest === 'function' ? (table.closest('.table-responsive') || table) : table;
            if (!host || typeof host.insertAdjacentElement !== 'function') {
                return null;
            }

            const wrapper = document.createElement('div');
            wrapper.className = 'table-pagination-bottom d-flex gap-2 align-items-center justify-content-center';
            wrapper.hidden = true;

            const prev = document.createElement('button');
            prev.type = 'button';
            prev.className = 'btn btn-sm btn-outline-secondary';
            prev.textContent = '‹ Zurück';
            prev.addEventListener('click', function () {
                if (state.page > 1) {
                    state.page -= 1;
                    applyAndPersist();
                }
            });

            const label = document.createElement('span');
            label.className = 'small text-muted';

            const next = document.createElement('button');
            next.type = 'button';
            next.className = 'btn btn-sm btn-outline-secondary';
            next.textContent = 'Weiter ›';
            next.addEventListener('click', function () {
                state.page += 1;
                applyAndPersist();
            });

            wrapper.appendChild(prev);
            wrapper.appendChild(label);
            wrapper.appendChild(next);
            host.insertAdjacentElement('afterend', wrapper);

            return { wrapper: wrapper, prev: prev, next: next, label: label };
        }

        function syncBottomPager(totalPages, showPageControls) {
            if (!bottomPager) {
                return;
            }
            bottomPager.wrapper.hidden = !showPageControls;
            bottomPager.prev.disabled = state.page <= 1;
            bottomPager.next.disabled = state.page >= totalPages;
            bottomPager.label.textContent = 'Seite ' + state.page + ' / ' + totalPages;
        }

        function syncFilterToggle() {
            if (!filterToggleButton || !pluginSlot) {
                return;
            }
            const hasPluginControls = pluginSlot.children && pluginSlot.children.length > 0;
            filterToggleButton.hidden = !hasPluginControls;
            const activeCount = countActiveFilters(state.pluginFilters);
            filterToggleButton.textContent = activeCount > 0 ? 'Filter (' + activeCount + ')' : 'Filter';
        }

        function syncResultFeedback(matchingCount) {
            syncFilterToggle();

            if (resultCountLabel) {
                resultCountLabel.textContent = formatResultCount(matchingCount, rows.length, {
                    one: container.dataset.countOne,
                    many: container.dataset.countMany,
                    of: container.dataset.countOf
                });
            }

            if (filterClearButton) {
                // Wird nach dem Neuladen aus gespeicherten Einstellungen gefiltert, bleibt der
                // Hinweis samt Ausweg sichtbar.
                const hasQuery = parseSearchTokens(state.searchQuery).length > 0;
                filterClearButton.hidden = !(hasQuery || matchingCount < rows.length);
            }

            if (!noResultsRow) {
                return;
            }

            const isEmpty = rows.length > 0 && matchingCount === 0;
            noResultsRow.hidden = !isEmpty;
            if (isEmpty) {
                const query = String(state.searchQuery || '').trim();
                noResultsMessage.textContent = query
                    ? 'Keine Treffer für „' + query + '“. '
                    : 'Keine Treffer für die gewählten Filter. ';
            }
        }

        function applyAndPersist() {
            applyRows();
            persistState();
            updateSortPanel();
        }

        function getTableViewportElement() {
            if (typeof table.closest === 'function') {
                const responsiveWrapper = table.closest('.table-responsive');
                if (responsiveWrapper) {
                    return responsiveWrapper;
                }
            }
            return table.parentElement || container;
        }

        function measureWidths() {
            const viewportElement = getTableViewportElement();
            const viewportElementWidth = viewportElement && viewportElement.clientWidth ? viewportElement.clientWidth : 0;
            const availableWidth = resolveAvailableWidth(viewportElementWidth);

            if (!viewportElement || !table) {
                return { availableWidth, requiredWidth: 0 };
            }

            const hadActiveView = Object.prototype.hasOwnProperty.call(container.dataset, 'activeView');
            const previousView = container.dataset.activeView;
            container.dataset.activeView = 'table';

            // Ensure layout is recalculated before measuring widths after view toggle.
            void table.offsetWidth;
            if (viewportElement) {
                void viewportElement.offsetWidth;
            }

            const requiredWidth = Math.max(
                table.scrollWidth || 0,
                table.clientWidth || 0,
                viewportElement ? (viewportElement.scrollWidth || 0) : 0
            );

            if (hadActiveView) {
                container.dataset.activeView = previousView;
            } else {
                delete container.dataset.activeView;
            }

            return { availableWidth, requiredWidth };
        }

        function getOverflowDelta(currentView) {
            const widths = measureWidths();
            const availableWidth = widths.availableWidth;
            let requiredWidth = widths.requiredWidth;

            if (availableWidth <= 0 || requiredWidth <= 0) {
                return 0;
            }

            if (currentView !== 'cards') {
                lastStableTableWidth = requiredWidth;
            }

            if (currentView === 'cards' && lastStableTableWidth > 0 && requiredWidth > lastStableTableWidth) {
                // Guard against inflated measurements while cards CSS is active.
                requiredWidth = lastStableTableWidth;
            }

            return requiredWidth - availableWidth;
        }

        function getAutoView(currentView, useHysteresis) {
            const overflowDelta = getOverflowDelta(currentView);
            return resolveAutoView(overflowDelta, currentView, useHysteresis !== false);
        }

        function getEffectiveView(activeMode, currentView, options) {
            if (activeMode !== 'auto') {
                return activeMode;
            }

            const autoCardsMaxWidth = readAutoCardsMaxWidth(container);
            if (autoCardsMaxWidth !== null && window.innerWidth <= autoCardsMaxWidth) {
                return 'cards';
            }

            return getAutoView(currentView, !(options && options.disableAutoHysteresis));
        }

        function applyEffectiveView(activeMode, options) {
            const currentView = container.dataset.activeView;
            const nextView = getEffectiveView(activeMode, currentView, options);
            container.dataset.activeView = nextView;
        }

        function persistMode(nextMode) {
            if (!window.ChorTablePrefs) {
                return;
            }

            const nextPrefs = Object.assign({}, prefs);
            if (nextMode === 'auto') {
                delete nextPrefs.viewOverride;
                delete nextPrefs.view;
            } else {
                nextPrefs.viewOverride = nextMode;
                delete nextPrefs.view;
            }

            window.ChorTablePrefs.write(tableId, nextPrefs);
            prefs = nextPrefs;
        }

        function syncModeButtons(activeMode) {
            modeButtons.forEach((btn) => {
                const buttonMode = btn.dataset.tableMode || btn.dataset.tableView;
                const isActive = buttonMode === activeMode;
                btn.classList.toggle('active', isActive);
                btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
        }

        function applyMode(nextMode, shouldPersist, options) {
            mode = normalizeMode(nextMode);
            applyEffectiveView(mode, options);
            syncModeButtons(mode);
            if (shouldPersist) {
                persistMode(mode);
            }
        }

        modeButtons.forEach((btn) => {
            btn.addEventListener('click', function () {
                const clickedMode = btn.dataset.tableMode || btn.dataset.tableView;

                if (clickedMode === 'auto') {
                    applyMode(clickedMode, true, { disableAutoHysteresis: true });
                    return;
                }

                applyMode(clickedMode, true);
            });
        });

        instantiatePlugins();

        applyRows();
        updateSortPanel();

        const initialWidths = measureWidths();
        if (initialWidths.requiredWidth > 0) {
            lastStableTableWidth = initialWidths.requiredWidth;
        }

        applyMode(mode, false);

        window.addEventListener('resize', function () {
            if (mode === 'auto') {
                const nextView = getEffectiveView(mode, container.dataset.activeView);
                if (container.dataset.activeView !== nextView) {
                    applyEffectiveView(mode);
                }
            }
        });

        if (typeof window.ResizeObserver === 'function') {
            const resizeObserver = new window.ResizeObserver(function () {
                if (mode === 'auto') {
                    const nextView = getEffectiveView(mode, container.dataset.activeView);
                    if (container.dataset.activeView !== nextView) {
                        applyEffectiveView(mode);
                    }
                }
            });

            resizeObserver.observe(table);
            const viewportElement = getTableViewportElement();
            if (viewportElement) {
                resizeObserver.observe(viewportElement);
            }
        }

        // Re-evaluate auto view when a Bootstrap accordion/collapse panel that
        // contains this table becomes visible. Tables inside collapsed panels
        // have zero dimensions at init time, so the initial measurement fails.
        var collapseParent = typeof container.closest === 'function'
            ? container.closest('.accordion-collapse, .collapse')
            : null;
        if (collapseParent) {
            collapseParent.addEventListener('shown.bs.collapse', function () {
                if (mode === 'auto') {
                    applyMode(mode, false, { disableAutoHysteresis: true });
                }
            });
        }

        if (searchInput) {
            searchInput.addEventListener('input', function () {
                state.searchQuery = searchInput.value;
                state.page = 1;
                applyAndPersist();
            });
        }

        sortButtons.forEach(function (header) {
            header.addEventListener('click', function (event) {
                const key = header.dataset.sortKey || '';
                if (!key) {
                    return;
                }

                const isShiftClick = Boolean(event && event.shiftKey);
                const initialSortDir = normalizeSortDir(header.dataset.sortInitialDir);

                if (isShiftClick) {
                    const nextSortColumns = normalizeSortColumns(state.sortColumns);
                    const existingIndex = nextSortColumns.findIndex(function (sortSpec) {
                        return sortSpec.key === key;
                    });

                    if (existingIndex === -1) {
                        if (nextSortColumns.length >= 3) {
                            nextSortColumns.pop();
                        }
                        nextSortColumns.push({ key: key, dir: initialSortDir });
                    } else if (existingIndex === 0) {
                        nextSortColumns[0] = {
                            key: key,
                            dir: nextSortColumns[0].dir === 'asc' ? 'desc' : 'asc'
                        };
                    } else {
                        const currentSort = nextSortColumns.splice(existingIndex, 1)[0];
                        nextSortColumns.unshift({
                            key: currentSort.key,
                            dir: currentSort.dir
                        });
                    }

                    setSortColumns(nextSortColumns);
                } else {
                    const currentPrimary = getPrimarySort(state.sortColumns);
                    if (state.sortColumns.length === 1 && currentPrimary && currentPrimary.key === key) {
                        setSortColumns([{ key: key, dir: currentPrimary.dir === 'asc' ? 'desc' : 'asc' }]);
                    } else {
                        setSortColumns([{ key: key, dir: initialSortDir }]);
                    }
                }

                state.page = 1;
                applyAndPersist();
            });
        });

        if (sortClearButton) {
            sortClearButton.addEventListener('click', function () {
                setSortColumns([]);
                state.page = 1;
                applyAndPersist();
            });
        }

        if (pageSizeSelect) {
            pageSizeSelect.addEventListener('change', function () {
                state.pageSize = normalizePageSize(pageSizeSelect.value, allowedPageSizes, defaults.pageSize);
                state.page = 1;
                applyAndPersist();
            });
        }

        if (pagePrevButton) {
            pagePrevButton.addEventListener('click', function () {
                if (state.page <= 1) {
                    return;
                }
                state.page -= 1;
                applyAndPersist();
            });
        }

        if (pageNextButton) {
            pageNextButton.addEventListener('click', function () {
                state.page += 1;
                applyAndPersist();
            });
        }

        if (filterClearButton && typeof filterClearButton.addEventListener === 'function') {
            filterClearButton.addEventListener('click', clearFilters);
        }

        if (resetButton) {
            resetButton.addEventListener('click', function () {
                state = createState(container, null, allowedPageSizes);
                resetPlugins();

                if (window.ChorTablePrefs && typeof window.ChorTablePrefs.clear === 'function') {
                    window.ChorTablePrefs.clear(tableId);
                    prefs = {};
                } else {
                    prefs = {};
                    persistState();
                }

                mode = 'auto';
                applyMode(mode, false, { disableAutoHysteresis: true });
                setSortColumns(state.sortColumns);
                applyRows();
                updateSortPanel();
            });
        }

    }

    if (typeof module === 'object' && module.exports) {
        module.exports = window.ChorTableEngine;
    }

    if (document) {
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-table-engine="true"]').forEach(initTable);
        });
    }
})(
    typeof window !== 'undefined' ? window : { ChorTableEngine: {} },
    typeof document !== 'undefined' ? document : null
);
