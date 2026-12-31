/**
 * Admin Submissions — hierarchical accordion view with AJAX expansion,
 * linked-form values dialog, and CSV export with form selector.
 */
document.addEventListener('DOMContentLoaded', function () {
    const config = window.SubmissionsConfig;
    if (!config) return;

    const scriptOptions = Joomla.getOptions('com_regforms') || {};
    const baseUrl = scriptOptions.baseUrl || 'index.php?option=com_regforms';

    const summaryUrl = (uuid) =>
        config.siteRoot + '/registration/' + encodeURIComponent(config.slug) + '?edit=' + encodeURIComponent(uuid);

    const linkedUrl = (uuid, formId) =>
        config.siteRoot + '/registration/' + encodeURIComponent(config.slug) + '?linked_to=' + encodeURIComponent(uuid) + '&form=' + encodeURIComponent(formId);

    // Cache for loaded children so we don't re-fetch on toggle
    const childCache = {};

    // ── Helpers ──────────────────────────────────────────────────

    // Text and attribute values: quotes too (innerHTML of a text node leaves them, which ends a title="…" early)
    function escapeHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    }

    function ajax(task, params) {
        const qs = new URLSearchParams({
            task: 'submissions.' + task,
            format: 'json',
            [config.token]: 1,
            ...params,
        });
        return fetch(baseUrl + '&' + qs.toString())
            .then(r => RegForms.parseJsonResponse(r))
            .then(json => {
                if (!json.success) throw new Error(json.message || Joomla.Text._('COM_REGFORMS_ERR_REQUEST_FAILED'));
                return json.data;
            });
    }

    const TEST_BADGE = '<span class="badge rf-chip rf-pending regforms-test-badge" title="Test entry: made while the tournament was a draft">Test</span>';

    function deleteButton(id) {
        return config.canDelete
            ? `<button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn delete-entry-btn" data-submission-id="${id}" title="Delete entry" aria-label="Delete entry">
                   <span class="icon-trash" aria-hidden="true"></span>
               </button>`
            : '';
    }

    // ── Linked completion badge ─────────────────────────────────

    // Change history (#81): shown when the entry has any
    function historyButton(id, count) {
        if (!count) return '';
        const label = `Change history (${count})`;
        return `<button type="button" class="btn btn-sm rf-btn rf-icon-btn history-btn" data-submission-id="${id}" title="${label}" aria-label="${label}">
                    <span class="icon-clock" aria-hidden="true"></span>
                </button>`;
    }

    // Schedule conflicts (U10): amber when the questions allow every one, red otherwise; the title lists them
    function conflictChip(flag) {
        if (!flag) return '';
        const title = escapeHtml(flag.lines.join('\n'));
        return flag.accepted
            ? `<span class="badge rf-chip rf-pending regforms-conflict" data-conflict="accepted" title="${title}">Conflict accepted</span>`
            : `<span class="badge rf-chip rf-error regforms-conflict" data-conflict="refused" title="${title}">Schedule conflict</span>`;
    }

    // Block-event clashes (N8) stored before the refusal; the title lists them
    function clashChip(lines) {
        if (!lines) return '';
        return `<span class="badge rf-chip rf-error regforms-block-clash" title="${escapeHtml(lines.join('\n'))}">Block clash</span>`;
    }

    // Edited by the family (N40): a label; the title gives the last edit
    function editedChip(flag) {
        if (!flag) return '';
        return `<span class="badge rf-chip rf-tag regforms-edited" title="${escapeHtml(flag.title)}">Edited</span>`;
    }

    // Email log (U8): shown when the entry has any. Failed and bounced addresses (EmailState::flag, built on the server):
    // red until someone was told, amber when notified; the title lists every address
    function emailFlagChip(flag) {
        if (!flag) return '';
        return `<span class="badge rf-chip rf-${flag.tone === 'pending' ? 'pending' : 'error'} regforms-email-flag" title="${escapeHtml(flag.title)}">${escapeHtml(flag.label)}</span>`;
    }
    function emailsButton(id, count) {
        if (!count) return '';
        const label = `Emails (${count})`;
        return `<button type="button" class="btn btn-sm rf-btn rf-icon-btn emails-btn" data-submission-id="${id}" title="${label}" aria-label="${label}">
                    <span class="icon-envelope" aria-hidden="true"></span>
                </button>`;
    }

    function formatDate(iso) {
        if (!iso) return '';
        const d = new Date(iso.replace(' ', 'T') + 'Z');
        if (isNaN(d)) return escapeHtml(iso);
        return d.toLocaleString();
    }

    // A linked form's cell (same as the division table's, default_tournament.php): Submitted / Missing when an
    // entry has at most one, else submitted/expected; a dash when there is nothing to submit
    function linkedCell(form, counts) {
        const c = counts || { done: 0, expected: 0 };
        if (c.expected === 0) return '<td class="text-center" data-linked-state="none"><span class="text-muted">&mdash;</span></td>';
        const done = c.done === c.expected;
        const text = form.single ? (done ? 'Submitted' : 'Missing') : `${c.done}/${c.expected}`;
        return `<td class="text-center" data-linked-state="${done ? 'done' : 'missing'}"><span class="badge rf-chip ${done ? 'rf-done' : 'rf-pending'}">${text}</span></td>`;
    }

    // ── Table layout (N37): headers wrap (3 lines), answers 2 lines; a cut answer opens the row at it ──

    const th = (text, kind, attrs = '') =>
        `<th scope="col" class="rf-col-${kind}"${attrs}><span class="rf-th-text" title="${escapeHtml(text)}">${escapeHtml(text)}</span></th>`;
    const answerCell = (text) => `<td class="rf-answer"><div class="rf-clamp">${escapeHtml(text)}</div></td>`;

    // The entry's own answers, in full, from its row (label: the column's header): the start of its expanded row
    function answersSection(row) {
        const heads = row.closest('table').tHead.rows[0].cells;
        const items = [];
        Array.from(row.cells).forEach((td, i) => {
            if (!td.classList.contains('rf-answer')) return;
            const text = td.textContent.trim();
            if (text === '') return;
            const label = heads[i].querySelector('.rf-th-text')?.title ?? heads[i].textContent.trim();
            items.push(`<div class="rf-answer-item" data-answer-col="${i}"><dt>${escapeHtml(label)}</dt><dd>${escapeHtml(text)}</dd></div>`);
        });
        return items.length
            ? `<div class="rf-answers-section mb-3"><h6 class="text-muted">Answers</h6><dl class="rf-answers">${items.join('')}</dl></div>`
            : '';
    }

    // Mark the answers that do not fit in 2 lines: they become a button that shows them in full
    function markCut(scope) {
        scope.querySelectorAll('td.rf-answer > .rf-clamp').forEach((div) => {
            if (div.offsetParent === null) return;   // in a closed row: measured when it opens
            const cut = div.scrollHeight > div.clientHeight + 1;
            div.parentElement.classList.toggle('rf-cut', cut);
            if (cut) {
                div.setAttribute('role', 'button');
                div.tabIndex = 0;
                div.title = 'Cut off: show in full';
            } else {
                div.removeAttribute('role');
                div.removeAttribute('tabindex');
                div.removeAttribute('title');
            }
        });
    }

    // Open a row's details (if closed) and bring one of its answers into view
    function openAt(td) {
        const row = td.closest('tr.submission-row');
        const col = Array.from(row.cells).indexOf(td);
        const btn = row.querySelector(':scope > td > .toggle-expand');
        const next = row.nextElementSibling;
        const isOpen = next && next.classList.contains('expanded-row') && !next.classList.contains('regforms-hidden');
        (isOpen ? Promise.resolve() : handleToggle(btn)).then(() => {
            const item = row.nextElementSibling?.querySelector(`:scope > td > .rf-answers-section .rf-answer-item[data-answer-col="${col}"]`);
            if (!item) return;
            // The Answers start at the row's left edge: scroll the tables (a nested one and the division's) back to it, and the
            // page to the answer. The item is display: contents (no box), so measure its label.
            for (let box = item.closest('.table-responsive'); box; box = box.parentElement.closest('.table-responsive')) {
                box.scrollTo({ left: 0, behavior: 'smooth' });
            }
            const label = item.firstElementChild.getBoundingClientRect();
            window.scrollBy({ top: label.top - window.innerHeight / 2, behavior: 'smooth' });
            item.classList.remove('rf-answer-target');
            void item.offsetWidth;   // restart the highlight
            item.classList.add('rf-answer-target');
        });
    }

    document.addEventListener('click', (e) => {
        const div = e.target.closest('.submissions-hierarchy td.rf-cut > .rf-clamp');
        if (div) openAt(div.parentElement);
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const div = e.target.closest?.('.submissions-hierarchy td.rf-cut > .rf-clamp');
        if (!div) return;
        e.preventDefault();
        openAt(div.parentElement);
    });
    let resizeTimer = null;
    window.addEventListener('resize', () => {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(() => document.querySelectorAll('.submissions-hierarchy table').forEach(markCut), 150);
    });

    // ── Render expanded children ────────────────────────────────

    function renderChildren(data, parentUuid, depth) {
        const parts = [];

        // Linked forms
        if (data.linkedForms && data.linkedForms.length > 0) {
            parts.push('<div class="linked-forms-section mb-3">');
            parts.push('<h6 class="text-muted">Linked Forms</h6>');
            parts.push('<ul class="list-unstyled ms-2">');
            for (const lf of data.linkedForms) {
                const statusHtml = lf.submitted
                    ? `<span class="badge rf-chip rf-done">Submitted</span>
                       <button type="button" class="btn btn-sm rf-btn rf-icon-btn ms-1 view-values-btn"
                               data-submission-id="${lf.submissionId}" data-submission-uuid="${escapeHtml(lf.submissionUuid)}" title="View values" aria-label="View values">
                           <span class="icon-eye" aria-hidden="true"></span>
                       </button>`
                    : '<span class="badge rf-chip rf-pending">Not submitted</span>';
                // Atum draws the new-tab glyph on a[target=_blank]
                const linkHtml = `<a href="${escapeHtml(linkedUrl(parentUuid, lf.formDefinitionId))}" target="_blank"
                           class="btn btn-sm rf-btn rf-icon-btn" title="Form link" aria-label="Form link"></a>`
                const dateHtml = lf.submitted
                    ? ` <small class="text-muted ms-2">Created: ${escapeHtml(formatDate(lf.created))}${lf.modified && lf.modified !== lf.created ? ' &middot; Modified: ' + escapeHtml(formatDate(lf.modified)) : ''}</small>`
                    : '';
                const testHtml = (lf.submitted && lf.isTest ? ' ' + TEST_BADGE : '') + (lf.emailFlag ? ' ' + emailFlagChip(lf.emailFlag) : '')
                    + (lf.scheduleConflict ? ' ' + conflictChip(lf.scheduleConflict) : '') + (lf.blockClash ? ' ' + clashChip(lf.blockClash) : '') + (lf.edited ? ' ' + editedChip(lf.edited) : '');
                const delHtml = lf.submitted ? ' ' + historyButton(lf.submissionId, lf.historyCount) + emailsButton(lf.submissionId, lf.emailCount) + deleteButton(lf.submissionId) : '';
                parts.push(`<li class="mb-1"><strong>${escapeHtml(lf.formTitle)}:</strong> ${statusHtml}${testHtml} ${linkHtml}${delHtml}${dateHtml}</li>`);
            }
            parts.push('</ul></div>');
        }

        // Sub-form groups
        for (const group of (data.subFormGroups || [])) {
            parts.push(`<div class="subform-group mb-3">`);
            parts.push(`<h6 class="text-muted">${escapeHtml(group.formTitle)} (${group.entries.length})</h6>`);

            if (group.entries.length > 0) {
                parts.push('<div class="table-responsive">');
                parts.push('<table class="table table-sm table-bordered nested-table rf-rows-middle">');
                parts.push('<thead><tr>');
                parts.push('<th class="w-1"><span class="visually-hidden">Expand</span></th>');
                parts.push(th('Flags', 'chip'));
                for (const lf of (group.linkedForms || [])) {
                    parts.push(th(lf.title, 'chip'));
                }
                for (const f of group.fields) {
                    parts.push(th(f.label, 'answer'));
                }
                parts.push('<th class="text-center">Sub-forms</th>');
                parts.push('<th>Created</th>');
                parts.push('<th>Modified</th>');
                parts.push('<th class="text-center">Actions</th>');
                parts.push('</tr></thead><tbody>');

                for (const entry of group.entries) {
                    parts.push(`<tr class="submission-row" data-submission-id="${entry.id}" data-uuid="${escapeHtml(entry.uuid)}">`);
                    parts.push(`<td>
                        <button type="button" class="btn btn-sm btn-link rf-toggle toggle-expand p-0" title="Expand" aria-expanded="false">
                            <span class="icon-chevron-right toggle-icon" aria-hidden="true"></span>
                        </button>
                    </td>`);
                    parts.push(`<td class="rf-flags">${entry.isTest ? TEST_BADGE : ''}${emailFlagChip(entry.emailFlag)}${conflictChip(entry.scheduleConflict)}${clashChip(entry.blockClash)}${editedChip(entry.edited)}</td>`);
                    for (const lf of (group.linkedForms || [])) {
                        parts.push(linkedCell(lf, entry.linked[lf.id]));
                    }
                    for (const f of group.fields) {
                        parts.push(answerCell(entry.values[f.label] ?? ''));
                    }
                    parts.push(`<td class="text-center">${entry.subFormCount > 0
                        ? `<span class="badge rf-chip rf-tag">${entry.subFormCount}</span>`
                        : '<span class="text-muted">0</span>'
                    }</td>`);
                    parts.push(`<td class="small submissions-date">${escapeHtml(formatDate(entry.created))}</td>`);
                    parts.push(`<td class="small submissions-date">${escapeHtml(formatDate(entry.modified))}</td>`);
                    parts.push(`<td class="text-center">
                        <a href="${escapeHtml(summaryUrl(entry.uuid))}" target="_blank"
                           class="btn btn-sm rf-btn rf-icon-btn" title="View Summary" aria-label="View Summary"></a>
                        ${historyButton(entry.id, entry.historyCount)}
                        ${emailsButton(entry.id, entry.emailCount)}
                        ${deleteButton(entry.id)}
                    </td>`);
                    parts.push('</tr>');
                }
                parts.push('</tbody></table>');
                parts.push('</div>');
            } else {
                parts.push('<p class="text-muted ms-2">No entries.</p>');
            }
            parts.push('</div>');
        }

        return parts.join('');
    }

    // ── Accordion expand/collapse ───────────────────────────────

    // Open or close a row's details; resolves once they are shown (or hidden)
    function handleToggle(btn) {
        const row = btn.closest('.submission-row');
        const submissionId = row.dataset.submissionId;
        const uuid = row.dataset.uuid;
        const icon = btn.querySelector('.toggle-icon');
        const nextRow = row.nextElementSibling;
        const opened = (open) => {
            icon.className = open ? 'icon-chevron-down toggle-icon' : 'icon-chevron-right toggle-icon';
            btn.setAttribute('aria-expanded', String(open));
            btn.title = open ? 'Collapse' : 'Expand';
            if (open) markCut(row.nextElementSibling);
        };

        // If already expanded, toggle visibility
        if (nextRow && nextRow.classList.contains('expanded-row')) {
            const isHidden = nextRow.classList.contains('regforms-hidden');
            nextRow.classList.toggle('regforms-hidden');
            opened(isHidden);
            return Promise.resolve();
        }

        // If cached, insert from cache
        if (childCache[submissionId]) {
            insertExpandedRow(row, childCache[submissionId], uuid);
            opened(true);
            return Promise.resolve();
        }

        // Fetch via AJAX
        icon.className = 'spinner-border spinner-border-sm toggle-icon';
        return ajax('getChildren', { submission_id: submissionId })
            .then(data => {
                childCache[submissionId] = data;
                insertExpandedRow(row, data, uuid);
                opened(true);
            })
            .catch(err => {
                opened(false);
                RegForms.AdminDialog.alert({ title: Joomla.Text._('COM_REGFORMS_ENTRIES_LOAD_FAILED'),
                    text: err.message, after: Joomla.Text._('COM_REGFORMS_ERR_RELOAD') });
            });
    }

    function insertExpandedRow(afterRow, data, uuid) {
        const colCount = afterRow.children.length;

        const expandedTr = document.createElement('tr');
        expandedTr.className = 'expanded-row';
        const td = document.createElement('td');
        td.colSpan = colCount;
        td.className = 'expanded-cell';
        td.innerHTML = answersSection(afterRow) + renderChildren(data, uuid);
        expandedTr.appendChild(td);

        afterRow.after(expandedTr);

        // Bind toggle buttons inside the expanded row
        expandedTr.querySelectorAll('.toggle-expand').forEach(innerBtn => {
            innerBtn.addEventListener('click', () => handleToggle(innerBtn));
        });

        expandedTr.querySelectorAll('.delete-entry-btn').forEach(dBtn => {
            dBtn.addEventListener('click', () => confirmDelete(parseInt(dBtn.dataset.submissionId)));
        });

        expandedTr.querySelectorAll('.history-btn').forEach(hBtn => {
            hBtn.addEventListener('click', () => showHistoryDialog(parseInt(hBtn.dataset.submissionId)));
        });

        expandedTr.querySelectorAll('.emails-btn').forEach(eBtn => {
            eBtn.addEventListener('click', () => showEmailsDialog(parseInt(eBtn.dataset.submissionId)));
        });

        // Bind view-values buttons
        expandedTr.querySelectorAll('.view-values-btn').forEach(vBtn => {
            vBtn.addEventListener('click', () => showValuesDialog(parseInt(vBtn.dataset.submissionId), vBtn.dataset.submissionUuid));
        });
    }

    // Bind division-level toggle buttons
    document.querySelectorAll('#divisionSubmissionsTable .toggle-expand').forEach(btn => {
        btn.addEventListener('click', () => handleToggle(btn));
    });

    // ── URL hash: sort and filters (#sort=<column>.<asc|desc>&q=…&status=…) ──────────
    // A reload or a copied link keeps both. The division tab is a query parameter (root_form_id).

    const hashState = new URLSearchParams(location.hash.replace(/^#/, ''));

    function writeHash() {
        const hash = hashState.toString();
        history.replaceState(null, '', location.pathname + location.search + (hash ? '#' + hash : ''));
    }

    // ── Sorting (division table, client-side) ───────────────────────
    // All division rows are on the page, so sorting is a reorder in the browser. An expanded
    // row stays directly under its parent.

    function initSorting(table) {
        const headCells = Array.from(table.tHead.rows[0].cells);
        const body = table.tBodies[0];
        const rows = Array.from(body.querySelectorAll(':scope > tr.submission-row'));
        rows.forEach((tr, i) => { tr.dataset.originalIndex = i; });
        // Same comparison as the option sorter in the field editor
        const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
        const lastCol = headCells.length - 1;   // first = expand toggle, last = actions: not sortable
        let state = null;                        // { col, dir } | null (original order)

        const sortKey = (tr, col) => {
            const td = tr.cells[col];
            return (td.dataset.sort ?? td.textContent).trim();
        };
        const originalOrder = (a, b) => a.dataset.originalIndex - b.dataset.originalIndex;

        function compare(a, b) {
            if (!state) return originalOrder(a, b);
            const ka = sortKey(a, state.col);
            const kb = sortKey(b, state.col);
            if (ka === '' || kb === '') {
                return ka === kb ? originalOrder(a, b) : (ka === '' ? 1 : -1);   // empty values last either way
            }
            const c = collator.compare(ka, kb);
            return c !== 0 ? (state.dir === 'asc' ? c : -c) : originalOrder(a, b);
        }

        function apply() {
            const pairs = rows.map(tr => {
                const next = tr.nextElementSibling;
                return [tr, next && next.classList.contains('expanded-row') ? next : null];
            });
            pairs.sort((x, y) => compare(x[0], y[0]));
            pairs.forEach(([tr, expanded]) => {
                body.append(tr);
                if (expanded) body.append(expanded);
            });
            headCells.forEach((th, col) => {
                if (!th.classList.contains('sortable')) return;
                th.setAttribute('aria-sort', state && state.col === col
                    ? (state.dir === 'asc' ? 'ascending' : 'descending') : 'none');
            });
            if (state) hashState.set('sort', state.col + '.' + state.dir);
            else hashState.delete('sort');
            writeHash();
        }

        headCells.forEach((th, col) => {
            if (col === 0 || col === lastCol) return;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'sort-btn';
            btn.append(...th.childNodes);
            th.append(btn);
            th.classList.add('sortable');
            btn.addEventListener('click', () => {
                if (!state || state.col !== col) state = { col, dir: 'asc' };
                else if (state.dir === 'asc') state = { col, dir: 'desc' };
                else state = null;
                apply();
            });
        });

        const m = /^(\d+)\.(asc|desc)$/.exec(hashState.get('sort') || '');
        if (m && Number(m[1]) > 0 && Number(m[1]) < lastCol) state = { col: Number(m[1]), dir: m[2] };
        apply();
    }

    // ── Filters (division table, client-side; plan Phase 7, U4/U6) ──
    // Every row is on the page, so a filter hides rows. Keys (also in the hash): q (text anywhere in the row),
    // status (team status), linked-<form id> (done | missing: rows without anything to submit match neither),
    // field + answer (a choice question's answer; Checkboxes hold several), test (hide | only), email (failed | bounced |
    // not-notified | notified: the row's data-email lists those of its addresses).

    function initFilters(table) {
        const bar = document.getElementById('submissionFilters');
        if (!bar) return;
        const controls = Array.from(bar.querySelectorAll('[data-filter-key]'));
        const colOf = {};
        Array.from(table.tHead.rows[0].cells).forEach((th, i) => { if (th.dataset.colKey) colOf[th.dataset.colKey] = i; });
        const rows = Array.from(table.tBodies[0].querySelectorAll(':scope > tr.submission-row'));
        const question = document.getElementById('filterQuestion');
        const answer = document.getElementById('filterAnswer');
        const count = document.getElementById('filterCount');

        function fillAnswers() {
            if (!question || !answer) return;
            const field = (config.choiceFields || []).find((f) => String(f.id) === question.value);
            const keep = answer.value;
            answer.replaceChildren(new Option('Any answer', ''));
            (field ? field.options : []).forEach((o) => answer.add(new Option(o, o)));
            answer.disabled = !field;
            answer.value = field && field.options.includes(keep) ? keep : '';
        }

        function values() {
            const v = {};
            controls.forEach((c) => { if (c.value) v[c.dataset.filterKey] = c.value.trim(); });
            return v;
        }

        function matches(tr, v) {
            if (v.q && !tr.textContent.toLowerCase().includes(v.q.toLowerCase())) return false;
            if (v.status && tr.dataset.status !== v.status) return false;
            if (v.test === 'hide' && tr.dataset.test) return false;
            if (v.test === 'only' && !tr.dataset.test) return false;
            if (v.email && !(tr.dataset.email || '').split(' ').includes(v.email)) return false;
            // edited (N40): yes | no (the row's data-edited)
            if (v.edited === 'yes' && !tr.dataset.edited) return false;
            if (v.edited === 'no' && tr.dataset.edited) return false;
            // problem (N36): any | a kind (the row's data-problems lists its kinds)
            if (v.problem && !(v.problem === 'any' ? !!tr.dataset.problems : (tr.dataset.problems || '').split(' ').includes(v.problem))) return false;
            for (const [key, want] of Object.entries(v)) {
                if (key.startsWith('linked-')) {
                    const td = tr.cells[colOf[key]];
                    if (!td || td.dataset.linkedState !== want) return false;
                }
            }
            if (v.field && v.answer) {
                const td = tr.cells[colOf['field-' + v.field]];
                const field = (config.choiceFields || []).find((f) => String(f.id) === v.field);
                const text = td ? td.textContent.trim() : '';
                const got = field && field.multi ? text.split('|').map((s) => s.trim()) : [text];
                if (!got.includes(v.answer)) return false;
            }
            return true;
        }

        function apply() {
            const v = values();
            let shown = 0;
            rows.forEach((tr) => {
                const hide = !matches(tr, v);
                tr.classList.toggle('regforms-hidden', hide);
                shown += hide ? 0 : 1;
                // An opened row's details follow it; a closed one's stay hidden
                const next = tr.nextElementSibling;
                if (next && next.classList.contains('expanded-row')) {
                    const open = !!tr.querySelector('.toggle-icon.icon-chevron-down');
                    next.classList.toggle('regforms-hidden', hide || !open);
                }
            });
            if (count) count.textContent = `Showing ${shown} of ${rows.length}`;
            markCut(table);
            controls.forEach((c) => {
                if (c.value) hashState.set(c.dataset.filterKey, c.value);
                else hashState.delete(c.dataset.filterKey);
            });
            writeHash();
        }

        function set(filters) {
            controls.forEach((c) => {
                const want = filters.get(c.dataset.filterKey) ?? '';
                if (c === answer) return;
                c.value = Array.from(c.options || []).some((o) => o.value === want) || c.tagName === 'INPUT' ? want : '';
            });
            fillAnswers();
            if (answer) answer.value = Array.from(answer.options).some((o) => o.value === filters.get('answer')) ? filters.get('answer') : '';
            apply();
        }

        controls.forEach((c) => c.addEventListener(c.tagName === 'INPUT' ? 'input' : 'change', () => {
            if (c === question) fillAnswers();
            apply();
        }));
        document.getElementById('filterClear')?.addEventListener('click', () => set(new URLSearchParams()));
        // Problems panel (N36): show the row in the table (filters that hide it are cleared), highlighted
        document.querySelectorAll('.problem-jump').forEach((btn) => btn.addEventListener('click', () => {
            const tr = table.querySelector(`:scope > tbody > tr.submission-row[data-submission-id="${btn.dataset.submissionId}"]`);
            if (!tr) return;
            if (tr.classList.contains('regforms-hidden')) set(new URLSearchParams());
            tr.scrollIntoView({ block: 'center', behavior: 'smooth' });
            tr.classList.remove('rf-row-target');
            void tr.offsetWidth;   // restart the highlight
            tr.classList.add('rf-row-target');
            tr.querySelector('.toggle-expand')?.focus({ preventScroll: true });
        }));
        document.querySelectorAll('.stat-filter-btn').forEach((btn) => btn.addEventListener('click', () => {
            set(new URLSearchParams(btn.dataset.filter));
            bar.scrollIntoView({ block: 'start' });
        }));
        set(hashState);
    }

    const divisionTable = document.getElementById('divisionSubmissionsTable');
    if (divisionTable) {
        initSorting(divisionTable);
        initFilters(divisionTable);
        markCut(divisionTable);
    }

    // ── Delete (entry + everything under it) ─────────────────────

    const deleteDialog = document.getElementById('deleteDialog');
    const deleteDialogBody = document.getElementById('deleteDialogBody');
    const deleteDialogConfirm = document.getElementById('deleteDialogConfirm');
    let pendingDeleteId = null;

    document.getElementById('deleteDialogClose')?.addEventListener('click', () => deleteDialog.close());
    document.getElementById('deleteDialogCancel')?.addEventListener('click', () => deleteDialog.close());

    document.querySelectorAll('#divisionSubmissionsTable > tbody > tr > td > .history-btn').forEach(btn => {
        btn.addEventListener('click', () => showHistoryDialog(parseInt(btn.dataset.submissionId)));
    });

    document.querySelectorAll('#divisionSubmissionsTable > tbody > tr > td > .emails-btn').forEach(btn => {
        btn.addEventListener('click', () => showEmailsDialog(parseInt(btn.dataset.submissionId)));
    });

    document.querySelectorAll('#divisionSubmissionsTable > tbody > tr > td > .delete-entry-btn').forEach(btn => {
        btn.addEventListener('click', () => confirmDelete(parseInt(btn.dataset.submissionId)));
    });

    function confirmDelete(submissionId) {
        pendingDeleteId = submissionId;
        deleteDialogConfirm.disabled = true;
        deleteDialogBody.innerHTML = '<div class="text-center"><span class="spinner-border spinner-border-sm"></span> ' + escapeHtml(Joomla.Text._('COM_REGFORMS_LOADING')) + '</div>';
        deleteDialog.showModal();

        ajax('deleteEntryPreview', { submission_id: submissionId })
            .then(data => {
                const items = Object.entries(data.summary)
                    .map(([title, n]) => `<li>${n} &times; ${escapeHtml(title)}</li>`).join('');
                deleteDialogBody.innerHTML = `<p>This permanently deletes the entry and everything under it, with all their answers:</p>
                    <ul class="delete-summary">${items}</ul><p class="mb-0">This cannot be undone.</p>`;
                deleteDialogConfirm.disabled = false;
            })
            .catch(err => {
                deleteDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
            });
    }

    deleteDialogConfirm?.addEventListener('click', () => {
        deleteDialogConfirm.disabled = true;
        fetch(baseUrl + '&task=submissions.deleteEntry&format=json', {
            method: 'POST',
            body: new URLSearchParams({ submission_id: pendingDeleteId, [config.token]: 1 }),
        })
            .then(r => RegForms.parseJsonResponse(r))
            .then(json => {
                if (!json.success) throw new Error(json.message || Joomla.Text._('COM_REGFORMS_ERR_REQUEST_FAILED'));
                window.location.reload();
            })
            .catch(err => {
                deleteDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)} ${escapeHtml(Joomla.Text._('COM_REGFORMS_ERR_RELOAD'))}</div>`;
            });
    });

    // ── Values Dialog (native <dialog>) ─────────────────────────

    const valuesDialog = document.getElementById('valuesDialog');
    const valuesDialogBody = document.getElementById('valuesDialogBody');
    const valuesDialogEdit = document.getElementById('valuesDialogEdit');

    document.getElementById('valuesDialogClose')?.addEventListener('click', () => valuesDialog.close());
    document.getElementById('valuesDialogCloseBtn')?.addEventListener('click', () => valuesDialog.close());

    function showValuesDialog(submissionId, uuid) {
        // View/Edit opens the linked submission's public summary page
        valuesDialogEdit.hidden = !uuid;
        valuesDialogEdit.href = uuid ? summaryUrl(uuid) : '#';
        valuesDialogBody.innerHTML = '<div class="text-center"><span class="spinner-border spinner-border-sm"></span> ' + escapeHtml(Joomla.Text._('COM_REGFORMS_LOADING')) + '</div>';
        valuesDialog.showModal();

        Promise.all([ajax('getFieldValues', { submission_id: submissionId }), ajax('getHistory', { submission_id: submissionId })])
            .then(([fields, history]) => {
                if (!fields || fields.length === 0) {
                    valuesDialogBody.innerHTML = '<p class="text-muted">No field values found.</p>';
                    return;
                }
                let html = '<dl class="row mb-0">';
                for (const f of fields) {
                    const chip = f.changed ? ' <span class="badge rf-chip rf-tag" title="This answer was changed after it was first submitted">changed</span>' : '';
                    html += `<dt class="col-sm-4">${escapeHtml(f.label)}${chip}</dt>`;
                    html += `<dd class="col-sm-8">${escapeHtml(f.value || '\u2014')}</dd>`;
                }
                html += '</dl>';
                if (history && history.length) {
                    html += `<h6 class="mt-3">History (${history.length})</h6>` + renderHistory(history);
                }
                valuesDialogBody.innerHTML = html;
            })
            .catch(err => {
                valuesDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
            });
    }

    // ── History Dialog (#81) ─────────────────────────────────────

    const historyDialog = document.getElementById('historyDialog');
    const historyDialogBody = document.getElementById('historyDialogBody');

    document.getElementById('historyDialogClose')?.addEventListener('click', () => historyDialog.close());
    document.getElementById('historyDialogCloseBtn')?.addEventListener('click', () => historyDialog.close());

    /** Newest first: When · Field · Before → After · By. No answer shows as an em dash. */
    function renderHistory(rows) {
        const cell = (v) => v === null || v === '' ? '<span class="text-muted">\u2014</span>' : escapeHtml(v);
        let html = '<div class="table-responsive"><table class="table table-sm rf-rows-middle rf-history-table mb-0">'
            + '<thead><tr><th>When</th><th>Field</th><th>Before</th><th>After</th><th>By</th></tr></thead><tbody>';
        for (const r of rows) {
            html += `<tr><td class="small submissions-date">${escapeHtml(formatDate(r.when))}</td><td>${escapeHtml(r.field)}</td>`
                + `<td>${cell(r.before)}</td><td>${cell(r.after)}</td><td class="small">${escapeHtml(r.by)}</td></tr>`;
        }
        return html + '</tbody></table></div>';
    }

    function showHistoryDialog(submissionId) {
        historyDialogBody.innerHTML = '<div class="text-center"><span class="spinner-border spinner-border-sm"></span> ' + escapeHtml(Joomla.Text._('COM_REGFORMS_LOADING')) + '</div>';
        historyDialog.showModal();
        ajax('getHistory', { submission_id: submissionId })
            .then(rows => {
                historyDialogBody.innerHTML = rows && rows.length ? renderHistory(rows) : '<p class="text-muted">No changes recorded.</p>';
            })
            .catch(err => {
                historyDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
            });
    }

    // ── Emails Dialog (U8: the entry's email log) ────────────────

    const emailsDialog = document.getElementById('emailsDialog');
    const emailsDialogBody = document.getElementById('emailsDialogBody');

    document.getElementById('emailsDialogClose')?.addEventListener('click', () => emailsDialog.close());
    document.getElementById('emailsDialogCloseBtn')?.addEventListener('click', () => emailsDialog.close());

    const EMAIL_RESULT = {
        sent: '<span class="badge rf-chip rf-done">Sent</span>',
        failed: '<span class="badge rf-chip rf-error">Failed</span>',
        no_recipient: '<span class="badge rf-chip rf-pending" title="No valid address in the recipient questions">No address</span>',
    };
    const ADDRESS_KIND = { field: '', fixed: 'fixed address', tournament: 'tournament BCC' };

    /** One address of an email: To/BCC, where it came from, and its bounce (red until someone was told, amber when notified) */
    function renderAddress(a) {
        const how = [a.bcc ? 'BCC' : '', ADDRESS_KIND[a.kind] || ''].filter(Boolean).join(', ');
        let html = `<span class="d-block rf-email-address">${escapeHtml(a.address)}${how ? ` <span class="text-muted">(${escapeHtml(how)})</span>` : ''}`;
        if (a.bounce) {
            html += ` <span class="badge rf-chip rf-${a.bounce.notified ? 'pending' : 'error'} regforms-bounce">Bounced${a.bounce.notified ? ' · notified' : ''}</span>`
                + `<span class="d-block small">${escapeHtml(formatDate(a.bounce.when))}${a.bounce.reason ? ' · ' + escapeHtml(a.bounce.reason) : ''} · ${escapeHtml(a.bounce.notice)}</span>`;
        }
        return html + '</span>';
    }

    /** Newest first: When · How · Subject · To · Result · By */
    function renderEmails(rows) {
        let html = '<div class="table-responsive"><table class="table table-sm rf-rows-middle rf-history-table rf-emails-table mb-0">'
            + '<thead><tr><th>When</th><th>How</th><th>Subject</th><th>To</th><th>Result</th><th>By</th></tr></thead><tbody>';
        for (const r of rows) {
            const result = (EMAIL_RESULT[r.status] || escapeHtml(r.status))
                + (r.error ? `<span class="d-block small">${escapeHtml(r.error)}</span>` : '')
                + (r.notice ? `<span class="d-block small regforms-email-notice">${escapeHtml(r.notice.charAt(0).toUpperCase() + r.notice.slice(1))}</span>` : '');
            // Per address from 1.36.0; older rows have the To line only
            let to = (r.addresses || []).length ? r.addresses.map(renderAddress).join('')
                : (r.to ? escapeHtml(r.to) : '<span class="text-muted">\u2014</span>');
            for (const rep of (r.reports || [])) {
                to += `<span class="d-block"><span class="badge rf-chip rf-error regforms-bounce">Bounce report</span>`
                    + `<span class="d-block small">${escapeHtml(formatDate(rep.when))} · ${escapeHtml(rep.address ? rep.address + ' is not an address this email went to' + (rep.reason ? ': ' + rep.reason : '') : rep.reason)}</span></span>`;
            }
            const subject = escapeHtml(r.subject) + (r.about ? `<span class="d-block small text-muted">About: ${escapeHtml(r.about)}</span>` : '');
            html += `<tr><td class="small submissions-date">${escapeHtml(formatDate(r.when))}</td><td class="small">${escapeHtml(r.how)}</td>`
                + `<td>${subject}</td><td class="small">${to}</td>`
                + `<td>${result}</td><td class="small">${escapeHtml(r.by || '')}</td></tr>`;
        }
        return html + '</tbody></table></div>';
    }

    function showEmailsDialog(submissionId) {
        emailsDialogBody.innerHTML = '<div class="text-center"><span class="spinner-border spinner-border-sm"></span> ' + escapeHtml(Joomla.Text._('COM_REGFORMS_LOADING')) + '</div>';
        emailsDialog.showModal();
        ajax('getEmails', { submission_id: submissionId })
            .then(rows => {
                emailsDialogBody.innerHTML = rows && rows.length ? renderEmails(rows) : '<p class="text-muted">No emails recorded.</p>';
            })
            .catch(err => {
                emailsDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
            });
    }

    // ── CSV Export Dialog (native <dialog>) ──────────────────────

    const exportDialog = document.getElementById('exportDialog');
    const formTreeContainer = document.getElementById('formTreeContainer');
    const btnExportCsv = document.getElementById('btnExportCsv');
    const btnDownloadCsv = document.getElementById('btnDownloadCsv');

    document.getElementById('exportDialogClose')?.addEventListener('click', () => exportDialog.close());
    document.getElementById('exportDialogCloseBtn')?.addEventListener('click', () => exportDialog.close());

    function renderFormTree(nodes, depth) {
        let html = `<ul${depth > 0 ? '' : ''}>`;
        for (const node of nodes) {
            const typeLabel = node.relationshipType !== 'division'
                ? ` <span class="badge rf-chip rf-tag">${escapeHtml(node.relationshipType)}</span>`
                : '';
            html += `<li class="mb-1">
                <label>
                    <input type="checkbox" class="form-check-input form-tree-checkbox"
                           value="${node.id}" checked>
                    ${escapeHtml(node.title)}${typeLabel}
                </label>`;
            if (node.children && node.children.length > 0) {
                html += renderFormTree(node.children, depth + 1);
            }
            html += '</li>';
        }
        html += '</ul>';
        return html;
    }

    if (btnExportCsv) {
        btnExportCsv.addEventListener('click', () => {
            formTreeContainer.innerHTML = renderFormTree(config.formTree, 0);

            // Wire up parent-child checkbox behavior
            formTreeContainer.querySelectorAll('.form-tree-checkbox').forEach(cb => {
                cb.addEventListener('change', () => {
                    const li = cb.closest('li');
                    const descendants = li.querySelectorAll('.form-tree-checkbox');
                    descendants.forEach(d => { d.checked = cb.checked; });
                });
            });

            exportDialog.showModal();
        });
    }

    // ── CSV Import Dialog ───────────────────────────────────────

    const importDialog = document.getElementById('importDialog');
    const btnImportCsv = document.getElementById('btnImportCsv');
    if (btnImportCsv && importDialog) {
        btnImportCsv.addEventListener('click', () => importDialog.showModal());
        document.getElementById('importDialogClose')?.addEventListener('click', () => importDialog.close());
        document.getElementById('importDialogCloseBtn')?.addEventListener('click', () => importDialog.close());
    }

    if (btnDownloadCsv) {
        btnDownloadCsv.addEventListener('click', () => {
            const checked = formTreeContainer.querySelectorAll('.form-tree-checkbox:checked');
            const formIds = Array.from(checked).map(cb => parseInt(cb.value));

            if (formIds.length === 0) {
                RegForms.AdminDialog.alert({ title: Joomla.Text._('COM_REGFORMS_EXPORT_NO_FORM_TITLE'), text: Joomla.Text._('COM_REGFORMS_EXPORT_NO_FORM') });
                return;
            }

            const includeMetadata = document.getElementById('includeMetadataCheckbox')?.checked ? 1 : 0;

            // Submit via hidden POST form for CSRF safety
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'index.php';
            form.classList.add('regforms-hidden');

            const fields = {
                option: 'com_regforms',
                task: 'submissions.exportCsv',
                tournament_id: config.tournamentId,
                form_ids: JSON.stringify(formIds),
                include_metadata: includeMetadata,
                [config.token]: 1,
            };
            for (const [key, value] of Object.entries(fields)) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = key;
                input.value = value;
                form.appendChild(input);
            }

            document.body.appendChild(form);
            form.submit();
            document.body.removeChild(form);
            exportDialog.close();
        });
    }
});
