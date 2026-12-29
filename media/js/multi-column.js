/**
 * Multi-column question (MULTI_COLUMN): the editor's twin of site/src/Service/MultiColumn.php, held to the same
 * cases (tests/Unit/multi-column-cases.json, checked in the browser suite). The save check's messages are the
 * server's, word for word. Rules: tech_docs/DATABASE.md ("Multi-column question").
 */
window.RegForms = window.RegForms || {};
RegForms.MultiColumn = (function () {
    const SEPARATOR = ' \u2014 ';
    const MAX_COLUMNS = 10;
    const MAX_ROWS = 5000;
    const MAX_CELL = 255;

    /** The table of a question from its field_config (an object or JSON text), normalised as the server does. */
    function table(config) {
        if (typeof config === 'string') {
            try { config = JSON.parse(config); } catch (e) { config = null; }
        }
        const raw = config && typeof config === 'object' && config.table && typeof config.table === 'object' ? config.table : {};
        const columns = (Array.isArray(raw.columns) ? raw.columns : []).filter((c) => c && typeof c === 'object').map((c) => ({
            id: parseInt(c.id, 10) || 0, label: String(c.label == null ? '' : c.label).trim(), code: String(c.code == null ? '' : c.code).trim(),
        }));
        const rows = (Array.isArray(raw.rows) ? raw.rows : []).map((r) => {
            const cells = {};
            columns.forEach((c) => {
                const v = r && typeof r === 'object' ? r[c.id] : '';
                cells[c.id] = typeof v === 'string' || typeof v === 'number' ? String(v).trim() : '';
            });
            return cells;
        });
        const ids = columns.map((c) => c.id);

        return { columns, key: parseInt(raw.key, 10) || 0, rows, nextId: Math.max(parseInt(raw.nextId, 10) || 0, ids.length ? Math.max(...ids) + 1 : 1) };
    }

    const isBlank = (row) => !Object.values(row).some((cell) => String(cell == null ? '' : cell).trim() !== '');
    const column = (t, id) => (t.columns || []).find((c) => c.id === id) || null;
    const compareKey = (v) => String(v).trim().toLowerCase();
    const length = (s) => Array.from(s).length;

    /** "3", "3 and 7", "3, 7 and 9", "3, 7, 9, 12, 15, …" */
    function numbers(list) {
        if (list.length > 5) return list.slice(0, 5).join(', ') + ', \u2026';
        const last = list[list.length - 1];

        return list.length > 1 ? list.slice(0, -1).join(', ') + ' and ' + last : String(last);
    }

    /** Why the table may not be stored: [string, ...] (the server's wording). */
    function problems(t) {
        const out = [];
        const columns = t.columns || [];
        if (!columns.length) return ['Add at least one column.'];
        if (columns.length > MAX_COLUMNS) out.push('A question can have at most ' + MAX_COLUMNS + ' columns.');
        const label = (c) => (c.label !== '' ? c.label : '(no label)');
        const ids = new Set();
        const codes = new Map();
        if (columns.some((c) => c.label === '')) out.push('Every column needs a label.');
        columns.forEach((c) => {
            if (c.id < 1 || ids.has(c.id)) out.push('Column "' + label(c) + '" has a missing or repeated id; reload the editor.');
            ids.add(c.id);
            if (!/^[a-z0-9]+(-[a-z0-9]+)*$/.test(c.code)) {
                out.push('Column "' + label(c) + '" needs a code: lowercase letters, numbers and hyphens.');
            } else {
                codes.set(c.code, (codes.get(c.code) || 0) + 1);
            }
        });
        codes.forEach((count, code) => { if (count > 1) out.push('The column code "' + code + '" is used by more than one column.'); });
        const key = column(t, t.key || 0);
        if (!key) out.push('Choose the key column.');
        const rows = t.rows || [];
        if (rows.length > MAX_ROWS) out.push('A question can have at most ' + MAX_ROWS + ' rows.');
        let offender = null;
        rows.some((row, n) => !isBlank(row) && columns.some((c) => {
            const cell = String(row[c.id] == null ? '' : row[c.id]);
            if (length(cell) > MAX_CELL) {
                offender = 'Row ' + (n + 1) + ', column "' + label(c) + '" is longer than ' + MAX_CELL + ' characters.';
            } else if (/[\x00-\x1f\x7f]/.test(cell)) {
                offender = 'Row ' + (n + 1) + ', column "' + label(c) + '" contains a line break or tab.';
            }

            return offender !== null;
        }));
        if (offender) out.push(offender);
        if (key) {
            const blank = [];
            const seen = new Map();
            rows.forEach((row, n) => {
                if (isBlank(row)) return;   // dropped when stored
                const value = String(row[key.id] == null ? '' : row[key.id]).trim();
                if (value === '') { blank.push(n + 1); return; }
                const k = compareKey(value);
                if (!seen.has(k)) seen.set(k, []);
                seen.get(k).push(n + 1);
            });
            if (blank.length) {
                out.push((blank.length === 1 ? 'Row ' + blank[0] + ' has' : 'Rows ' + numbers(blank) + ' have') + ' no value in the key column "' + key.label + '".');
            }
            const repeated = Array.from(seen.values()).filter((list) => list.length > 1);
            repeated.some((list, i) => {
                if (i === 5) {
                    out.push('And ' + (repeated.length - 5) + ' more repeated values in the key column "' + key.label + '".');
                    return true;
                }
                out.push('The key column "' + key.label + '" must be unique: "' + String(rows[list[0] - 1][key.id]).trim() + '" is in rows ' + numbers(list) + '.');

                return false;
            });
        }

        return out;
    }

    /** A row as people read it: its non-empty cells in column order, "School — 30 — Alternate". */
    function shown(t, row) {
        return (t.columns || []).map((c) => String(row[c.id] == null ? '' : row[c.id]).trim()).filter((v) => v !== '').join(SEPARATOR);
    }

    /** A stored answer's cells by column id ({"1":"Oakbrook",…}), or null when it is not a stored row. */
    function cells(stored) {
        stored = String(stored == null ? '' : stored).trim();
        if (stored === '' || stored[0] !== '{') return null;
        let decoded;
        try { decoded = JSON.parse(stored); } catch (e) { return null; }
        if (!decoded || typeof decoded !== 'object' || Array.isArray(decoded) || !Object.keys(decoded).length) return null;
        const out = {};
        Object.keys(decoded).forEach((id) => {
            const v = decoded[id];
            out[parseInt(id, 10) || 0] = typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean' ? String(v).trim() : '';
        });
        return out;
    }

    /** The table's row whose key is exactly $key (trimmed), or null. */
    function rowByKey(t, key) {
        key = String(key == null ? '' : key).trim();
        if (key === '') return null;
        return (t.rows || []).find((row) => String(row[t.key] == null ? '' : row[t.key]).trim() === key) || null;
    }

    /** What a stored answer (or a bare key) is: {key, row: the table's row for that key, else the stored cells, known}. */
    function resolve(t, stored) {
        const c = cells(stored);
        const key = c !== null ? (c[t.key] || '') : String(stored == null ? '' : stored).trim();
        if (key === '') return { key: '', row: c, known: false };
        const row = rowByKey(t, key);
        return { key, row: row || c, known: row !== null };
    }

    /** One cell of an answer: the table's current cell for its key, else the stored cell. */
    function cell(t, stored, columnId) {
        if (String(stored == null ? '' : stored).trim() === '') return '';
        const r = resolve(t, stored);
        if (r.row === null) return columnId === t.key ? r.key : '';
        return String(r.row[columnId] == null ? '' : r.row[columnId]).trim();
    }

    /** A column code from its label (lowercase letters, numbers, hyphens), as the field code editor makes them. */
    function slug(label) {
        return String(label).toLowerCase().replace(/[^a-z0-9-]/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '');
    }

    /** The table as field_config.table is stored (blank rows dropped). */
    function toConfig(t) {
        return {
            columns: t.columns.map((c) => ({ id: c.id, label: c.label.trim(), code: c.code.trim() })),
            key: t.key, nextId: t.nextId,
            rows: t.rows.filter((row) => !isBlank(row)).map((row) => {
                const cells = {};
                t.columns.forEach((c) => { cells[c.id] = String(row[c.id] == null ? '' : row[c.id]).trim(); });

                return cells;
            }),
        };
    }

    return { table, problems, shown, slug, toConfig, column, cells, rowByKey, resolve, cell, SEPARATOR };
})();
