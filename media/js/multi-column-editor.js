/**
 * Multi-column question editor (admin field editor, type MULTI_COLUMN): the columns list (label, code, key, order) and
 * the rows table (cells, order, sort by any column, paste from a spreadsheet). It reads and writes
 * field_config.table through the field editor's JSON textarea; the checks are RegForms.MultiColumn's, the server's
 * word for word. Rules: tech_docs/ADMIN.md ("Multi-column question").
 */
window.RegForms = window.RegForms || {};
RegForms.MultiColumnEditor = (function () {
    const MC = RegForms.MultiColumn;
    const SEPARATORS = { tab: '\t', comma: ',', semicolon: ';', pipe: '|' };
    /** A language string (passed by the question editor's view) with %s / %d / %1$s filled in. */
    const t = (key, ...args) => {
        let i = 0;
        return Joomla.Text._(key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++]));
    };

    /** @param {{configTextarea: HTMLTextAreaElement}} opts */
    function init(opts) {
        const $ = (id) => document.getElementById(id);
        const columnsEl = $('mcColumns');
        const table = $('mcRowsTable');
        const head = table.tHead;
        const body = table.tBodies[0];
        const locked = !!document.querySelector('#adminForm fieldset.rf-locked');
        const codesByHand = new Set();    // ids of the columns whose code is not the label's slug
        let state = null;
        let built = false;

        function load() {
            state = MC.table(opts.configTextarea.value);
            // Option limits (13b step 5b): one per row, stored by the row's key; kept on the row while editing
            let limits = {};
            try { limits = (JSON.parse(opts.configTextarea.value || '{}') || {}).optionLimits || {}; } catch (e) { limits = {}; }
            state.rows.forEach((row) => {
                const n = parseInt(limits[String(row[state.key] == null ? '' : row[state.key]).trim()], 10);
                if (n > 0) row._limit = n;
            });
            if (!state.columns.length) {
                const first = t('COM_REGFORMS_MC_COLUMN_N', 1);
                state = { columns: [{ id: 1, label: first, code: MC.slug(first) }], key: 1, rows: [], nextId: 2 };
            }
            state.columns.forEach((c) => { if (c.code !== MC.slug(c.label)) codesByHand.add(c.id); });
        }

        /** The table as the check sees it: blank lines kept, so row numbers are the editor's. */
        const current = () => MC.table({ table: { columns: state.columns, key: state.key, nextId: state.nextId, rows: state.rows } });
        const el = (tag, className, text) => {
            const e = document.createElement(tag);
            if (className) e.className = className;
            if (text !== undefined) e.textContent = text;

            return e;
        };
        const iconButton = (icon, title, extra) => {
            const b = el('button', 'btn btn-sm rf-btn-danger rf-icon-btn' + (extra ? ' ' + extra : ''));
            b.type = 'button';
            b.title = title;
            b.setAttribute('aria-label', title);
            b.appendChild(el('span', icon));
            b.firstChild.setAttribute('aria-hidden', 'true');

            return b;
        };

        // ---- columns ----
        function renderColumns() {
            columnsEl.textContent = '';
            state.columns.forEach((c) => {
                const row = el('div', 'option-row rf-dense-row rf-mc-column');
                row.dataset.colId = String(c.id);
                row.draggable = !locked;
                const handle = el('span', 'drag-handle' + (locked ? ' regforms-hidden' : ''));
                handle.title = t('COM_REGFORMS_TREE_DRAG');
                handle.textContent = '\u2630';
                const label = el('input', 'form-control form-control-sm rf-mc-label');
                label.type = 'text';
                label.value = c.label;
                label.placeholder = t('COM_REGFORMS_MC_COLUMN_LABEL');
                label.setAttribute('aria-label', t('COM_REGFORMS_MC_COLUMN_LABEL'));
                const code = el('input', 'form-control form-control-sm rf-mc-code');
                code.type = 'text';
                code.value = c.code;
                code.placeholder = t('COM_REGFORMS_MC_CODE_PLACEHOLDER');
                code.setAttribute('aria-label', t('COM_REGFORMS_MC_COLUMN_CODE'));
                const keyWrap = el('label', 'rf-mc-key');
                const key = el('input', 'form-check-input');
                key.type = 'radio';
                key.name = 'mc_key';
                key.value = String(c.id);
                key.checked = state.key === c.id;
                keyWrap.append(key, el('span', '', t('COM_REGFORMS_MC_KEY')));
                keyWrap.title = t('COM_REGFORMS_MC_KEY_TITLE');
                const remove = iconButton('icon-trash', t('COM_REGFORMS_MC_REMOVE_COLUMN'));
                row.append(handle, label, code, keyWrap, remove);

                label.addEventListener('input', () => {
                    c.label = label.value;
                    if (!codesByHand.has(c.id)) { c.code = MC.slug(c.label); code.value = c.code; }
                    renderRowsHead();
                    refresh();
                });
                code.addEventListener('input', () => {
                    codesByHand.add(c.id);
                    code.value = code.value.toLowerCase().replace(/[^a-z0-9-]/g, '-');
                    c.code = code.value;
                    refresh();
                });
                code.addEventListener('change', () => { code.value = c.code = MC.slug(code.value); refresh(); });
                key.addEventListener('change', () => { state.key = c.id; renderRowsHead(); refresh(); });
                remove.addEventListener('click', () => removeColumn(c));
                row.addEventListener('dragstart', (e) => { draggedColumn = row; row.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; });
                row.addEventListener('dragend', () => {
                    row.classList.remove('dragging');
                    draggedColumn = null;
                    const order = Array.from(columnsEl.children).map((r) => parseInt(r.dataset.colId, 10));
                    state.columns.sort((a, b) => order.indexOf(a.id) - order.indexOf(b.id));
                    renderRows();
                    renderSortOptions();
                    refresh();
                });
                columnsEl.appendChild(row);
            });
        }
        let draggedColumn = null;
        columnsEl.addEventListener('dragover', (e) => {
            e.preventDefault();
            const target = e.target.closest('.rf-mc-column');
            if (draggedColumn && target && target !== draggedColumn) {
                const rect = target.getBoundingClientRect();
                columnsEl.insertBefore(draggedColumn, e.clientY < rect.top + rect.height / 2 ? target : target.nextSibling);
            }
        });

        function removeColumn(c) {
            if (state.columns.length < 2) {
                RegForms.AdminDialog.alert({ title: t('COM_REGFORMS_MC_LAST_COLUMN_TITLE'), text: t('COM_REGFORMS_MC_LAST_COLUMN') });
                return;
            }
            const remove = () => {
                state.columns = state.columns.filter((x) => x.id !== c.id);
                state.rows.forEach((r) => { delete r[c.id]; });
                if (state.key === c.id) state.key = state.columns[0].id;
                renderAll();
            };
            const filled = state.rows.filter((r) => String(r[c.id] || '').trim() !== '').length;
            if (!filled) {
                remove();
                return;
            }
            RegForms.AdminDialog.confirm({
                id: 'removeColumnDialog', title: t('COM_REGFORMS_MC_REMOVE_COLUMN_TITLE', c.label || c.code),
                text: t(filled === 1 ? 'COM_REGFORMS_MC_REMOVE_COLUMN_CONFIRM_1' : 'COM_REGFORMS_MC_REMOVE_COLUMN_CONFIRM', filled),
                ok: t('COM_REGFORMS_MC_REMOVE_COLUMN'), danger: true,
            }).then((go) => { if (go) remove(); });
        }

        function addColumn() {
            const id = state.nextId++;
            state.columns.push({ id, label: '', code: '' });
            state.rows.forEach((r) => { r[id] = ''; });
            renderAll();
            const input = columnsEl.querySelector('.rf-mc-column:last-child .rf-mc-label');
            if (input) input.focus();
        }

        // ---- rows ----
        function renderRowsHead() {
            head.textContent = '';
            const tr = el('tr');
            tr.appendChild(el('th', 'rf-mc-handle-col'));
            state.columns.forEach((c) => {
                const th = el('th', '', c.label || t('COM_REGFORMS_MC_NO_LABEL'));
                th.scope = 'col';
                if (c.id === state.key) {
                    th.appendChild(document.createTextNode(' '));
                    th.appendChild(el('span', 'badge rf-chip rf-tag', t('COM_REGFORMS_MC_KEY')));
                }
                tr.appendChild(th);
            });
            const limit = el('th', 'rf-mc-limit-col', t('COM_REGFORMS_MC_LIMIT'));
            limit.scope = 'col';
            limit.title = t('COM_REGFORMS_MC_LIMIT_TITLE');
            tr.appendChild(limit);
            tr.appendChild(el('th', 'rf-actions-col'));
            head.appendChild(tr);
        }

        function rowElement(row) {
            const tr = el('tr', 'rf-mc-row');
            tr._row = row;
            const handleCell = el('td', 'rf-mc-handle-col');
            const handle = el('span', 'drag-handle' + (locked ? ' regforms-hidden' : ''));
            handle.title = t('COM_REGFORMS_TREE_DRAG');
            handle.textContent = '\u2630';
            handleCell.appendChild(handle);
            tr.appendChild(handleCell);
            state.columns.forEach((c) => {
                const td = el('td');
                const input = el('input', 'form-control form-control-sm rf-mc-cell');
                input.type = 'text';
                input.value = row[c.id] === undefined ? '' : row[c.id];
                input.setAttribute('aria-label', c.label || t('COM_REGFORMS_MC_CELL'));
                input.addEventListener('input', () => { row[c.id] = input.value; refresh(); });
                td.appendChild(input);
                tr.appendChild(td);
            });
            const limitCell = el('td', 'rf-mc-limit-col');
            const limit = el('input', 'form-control form-control-sm rf-mc-limit');
            limit.type = 'number';
            limit.min = '0';
            limit.step = '1';
            limit.placeholder = '\u221e';
            limit.setAttribute('aria-label', t('COM_REGFORMS_MC_LIMIT'));
            limit.value = row._limit ? String(row._limit) : '';
            limit.addEventListener('input', () => { const n = parseInt(limit.value, 10); if (n > 0) row._limit = n; else delete row._limit; });
            limitCell.appendChild(limit);
            tr.appendChild(limitCell);
            const actions = el('td', 'rf-actions-col');
            const remove = iconButton('icon-trash', t('COM_REGFORMS_MC_REMOVE_ROW'));
            remove.addEventListener('click', () => {
                state.rows.splice(state.rows.indexOf(row), 1);
                tr.remove();
                refresh();
            });
            actions.appendChild(remove);
            tr.appendChild(actions);
            // A row drags by its handle only (a draggable row would swallow text selection in its inputs)
            handle.addEventListener('mousedown', () => { tr.draggable = !locked; });
            tr.addEventListener('dragstart', (e) => { draggedRow = tr; tr.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; });
            tr.addEventListener('dragend', () => {
                tr.classList.remove('dragging');
                tr.draggable = false;
                draggedRow = null;
                state.rows = Array.from(body.children).map((r) => r._row);
                refresh();
            });

            return tr;
        }
        let draggedRow = null;
        body.addEventListener('dragover', (e) => {
            e.preventDefault();
            const target = e.target.closest('.rf-mc-row');
            if (draggedRow && target && target !== draggedRow) {
                const rect = target.getBoundingClientRect();
                body.insertBefore(draggedRow, e.clientY < rect.top + rect.height / 2 ? target : target.nextSibling);
            }
        });

        function renderRows() {
            renderRowsHead();
            body.textContent = '';
            state.rows.forEach((row) => body.appendChild(rowElement(row)));
        }

        function addRow(focus) {
            const row = {};
            state.columns.forEach((c) => { row[c.id] = ''; });
            state.rows.push(row);
            const tr = rowElement(row);
            body.appendChild(tr);
            refresh();
            if (focus) tr.querySelector('.rf-mc-cell').focus();
        }

        function renderSortOptions() {
            const select = $('mcSortColumn');
            const keep = select.value;
            select.textContent = '';
            state.columns.forEach((c) => {
                const o = el('option', '', c.label || t('COM_REGFORMS_MC_NO_LABEL'));
                o.value = String(c.id);
                select.appendChild(o);
            });
            if (keep) select.value = keep;
            if (!select.value && select.options.length) select.selectedIndex = Math.max(0, state.columns.findIndex((c) => c.id === state.key));
        }

        function sortRows() {
            const id = parseInt($('mcSortColumn').value, 10);
            state.rows.sort((a, b) => String(a[id] || '').toLowerCase().localeCompare(String(b[id] || '').toLowerCase(), undefined, { numeric: true, sensitivity: 'base' }));
            renderRows();
            refresh();
        }

        // ---- paste from a spreadsheet ----
        function pasteHelp() {
            $('mcPasteHelp').textContent = t('COM_REGFORMS_MC_PASTE_HELP', state.columns.map((c) => c.label || t('COM_REGFORMS_MC_NO_LABEL')).join(', '))
                + (state.columns.length === 1 ? t('COM_REGFORMS_MC_PASTE_HELP_ONE') : '');
        }

        /** Rows of pasted text, or {error}. */
        function parsePaste(text, separator) {
            const n = state.columns.length;
            const rows = [];
            const lines = text.replace(/\r\n?/g, '\n').split('\n');
            for (let i = 0; i < lines.length; i++) {
                if (lines[i].trim() === '') continue;
                const cells = n === 1 ? [lines[i].trim()] : lines[i].split(SEPARATORS[separator]).map((c) => c.trim());
                if (cells.length > n) {
                    return { error: t(n === 1 ? 'COM_REGFORMS_MC_PASTE_TOO_MANY_1' : 'COM_REGFORMS_MC_PASTE_TOO_MANY', i + 1, cells.length, n) };
                }
                const row = {};
                state.columns.forEach((c, k) => { row[c.id] = cells[k] || ''; });
                rows.push(row);
            }

            return { rows };
        }

        function paste(append) {
            const text = $('mcPasteInput').value;
            const error = $('mcPasteError');
            if (!text.trim()) return;
            const parsed = parsePaste(text, $('mcPasteSeparator').value);
            error.textContent = parsed.error || '';
            error.classList.toggle('regforms-hidden', !parsed.error);
            if (parsed.error) return;
            state.rows = append ? state.rows.concat(parsed.rows) : parsed.rows;
            $('mcPasteInput').value = '';
            $('mcPastePanel').classList.add('regforms-hidden');
            renderRows();
            refresh();
        }

        // ---- problems and counts ----
        function refresh() {
            const problems = MC.problems(current());
            const box = $('mcRowProblems');
            box.textContent = '';
            problems.forEach((p) => box.appendChild(el('div', '', p)));
            box.classList.toggle('regforms-hidden', !problems.length);
            const filled = state.rows.filter((r) => Object.values(r).some((v) => String(v).trim() !== '')).length;
            $('mcRowCount').textContent = t(filled === 1 ? 'COM_REGFORMS_MC_N_ROWS_1' : 'COM_REGFORMS_MC_N_ROWS', filled);
        }

        function renderAll() {
            renderColumns();
            renderRows();
            renderSortOptions();
            pasteHelp();
            refresh();
        }

        function build() {
            if (built) return;
            built = true;
            load();
            $('mcAddColumn').addEventListener('click', addColumn);
            $('mcAddRow').addEventListener('click', () => addRow(true));
            $('mcSort').addEventListener('click', sortRows);
            $('mcTogglePaste').addEventListener('click', () => { pasteHelp(); $('mcPastePanel').classList.toggle('regforms-hidden'); });
            $('mcPasteCancel').addEventListener('click', () => $('mcPastePanel').classList.add('regforms-hidden'));
            $('mcPasteReplace').addEventListener('click', () => paste(false));
            $('mcPasteAppend').addEventListener('click', () => paste(true));
            renderAll();
        }

        return {
            /** Build the editor on first use (a field of another type never renders it). */
            ensure: build,
            /** Write the table into the config object. */
            serialize(config) {
                build();
                config.table = MC.toConfig(state);
                const limits = {};
                state.rows.forEach((row) => {
                    const key = String(row[state.key] == null ? '' : row[state.key]).trim();
                    if (key !== '' && row._limit > 0) limits[key] = row._limit;
                });
                if (Object.keys(limits).length) config.optionLimits = limits; else delete config.optionLimits;
            },
            /** The table being edited, as stored (Fill from compares its columns). */
            table() {
                build();

                return MC.toConfig(state);
            },
            /** Problems that block the save (the server's wording). */
            problems() {
                build();

                return MC.problems(current());
            },
        };
    }

    return { init };
})();
