/**
 * Admin Submissions (plan Phase 10 redesign): the division table (sort, filters in the URL hash, More filters, cut
 * answers), the side panel that shows any entry (task getEntry), and the dialogs (history, emails, delete, export,
 * import). tech_docs/ADMIN.md "Submissions".
 */
document.addEventListener('DOMContentLoaded', function () {
    const config = window.SubmissionsConfig;
    if (!config) return;

    const scriptOptions = Joomla.getOptions('com_regforms') || {};
    const baseUrl = scriptOptions.baseUrl || 'index.php?option=com_regforms';
    const t = (key, ...args) => { let i = 0; return Joomla.Text._(key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++])); };

    const summaryUrl = (uuid) =>
        config.siteRoot + '/registration/' + encodeURIComponent(config.slug) + '?edit=' + encodeURIComponent(uuid);
    const linkedUrl = (uuid, formId) =>
        config.siteRoot + '/registration/' + encodeURIComponent(config.slug) + '?linked_to=' + encodeURIComponent(uuid) + '&form=' + encodeURIComponent(formId);

    // Text and attribute values: quotes too (innerHTML of a text node leaves them, which ends a title="…" early)
    function escapeHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    }

    function ajax(task, params) {
        const qs = new URLSearchParams({ task: 'submissions.' + task, format: 'json', [config.token]: 1, ...params });
        return fetch(baseUrl + '&' + qs.toString())
            .then(r => RegForms.parseJsonResponse(r))
            .then(json => {
                if (!json.success) throw new Error(json.message || t('COM_REGFORMS_ERR_REQUEST_FAILED'));
                return json.data;
            });
    }

    const loading = () => '<div class="text-center"><span class="spinner-border spinner-border-sm"></span> ' + escapeHtml(t('COM_REGFORMS_LOADING')) + '</div>';
    const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

    // ── Chips (as the table's, default_tournament.php) and the completion wording ──

    const chip = (cls, text, title = '', extra = '') =>
        `<span class="badge rf-chip ${cls}"${extra}${title ? ` title="${escapeHtml(title)}"` : ''}>${escapeHtml(text)}</span>`;

    function entryChips(e) {
        let out = e.isTest ? chip('rf-pending regforms-test-badge', t('COM_REGFORMS_SUBMISSIONS_TEST'), t('COM_REGFORMS_SUBMISSIONS_TEST_TITLE')) : '';
        if (e.emailFlag) out += chip(`rf-${e.emailFlag.tone === 'pending' ? 'pending' : 'error'} regforms-email-flag`, e.emailFlag.label, e.emailFlag.title);
        if (e.scheduleConflict) {
            out += e.scheduleConflict.accepted
                ? chip('rf-pending regforms-conflict', t('COM_REGFORMS_PROBLEM_KIND_CONFLICT_ACCEPTED'), e.scheduleConflict.lines.join('\n'), ' data-conflict="accepted"')
                : chip('rf-error regforms-conflict', t('COM_REGFORMS_PROBLEM_KIND_CONFLICT'), e.scheduleConflict.lines.join('\n'), ' data-conflict="refused"');
        }
        if (e.blockClash) out += chip('rf-error regforms-block-clash', t('COM_REGFORMS_PROBLEM_KIND_BLOCK_CLASH'), e.blockClash.join('\n'));
        if (e.edited) out += chip('rf-tag regforms-edited', t('COM_REGFORMS_SUBMISSIONS_EDITED'), e.edited.title);
        return out;
    }

    // One wording everywhere: Submitted / Not submitted when at most one is expected, else "n of m submitted"
    function doneChip(done, expected, single) {
        if (!expected) return '<span class="text-muted">&mdash;</span>';
        const ok = done === expected;
        const text = single ? t(ok ? 'COM_REGFORMS_SUBMISSIONS_SUBMITTED' : 'COM_REGFORMS_SUBMISSIONS_NOT_SUBMITTED')
            : t('COM_REGFORMS_SUBMISSIONS_N_OF_M_SUBMITTED', done, expected);
        return chip(ok ? 'rf-done' : 'rf-pending', text);
    }

    const iconButton = (label, icon, cls, attrs) =>
        `<button type="button" class="btn btn-sm ${cls} rf-icon-btn" title="${escapeHtml(label)}" aria-label="${escapeHtml(label)}" ${attrs}><span class="icon-${icon}" aria-hidden="true"></span></button>`;
    // Atum draws the new-tab glyph on a[target=_blank]
    const iconLink = (label, href) =>
        `<a href="${escapeHtml(href)}" target="_blank" class="btn btn-sm rf-btn rf-icon-btn" title="${escapeHtml(label)}" aria-label="${escapeHtml(label)}"></a>`;

    // ── URL hash: sort, filters and the entry in the panel (#sort=<column>.<asc|desc>&q=…&entry=<id>) ──
    // A reload or a copied link keeps them. The division tab is a query parameter (root_form_id).

    const hashState = new URLSearchParams(location.hash.replace(/^#/, ''));

    function writeHash() {
        const hash = hashState.toString();
        history.replaceState(null, '', location.pathname + location.search + (hash ? '#' + hash : ''));
    }

    // ── Sorting: the division table (remembered in the hash) and the panel's tables (not remembered) ──

    const sortKey = (tr, col) => {
        const cell = tr.cells[col];
        return cell ? (cell.dataset.sort ?? cell.textContent).trim() : '';
    };

    /**
     * Header buttons that sort a table's body rows: ascending, descending, then back to the original order. $remember
     * keeps the sort in the hash. Returns set(col, dir).
     */
    function sortable(table, { remember = false, initial = null } = {}) {
        const headCells = Array.from(table.tHead.rows[0].cells);
        const body = table.tBodies[0];
        const rows = Array.from(body.rows);
        rows.forEach((tr, i) => { tr.dataset.originalIndex = i; });
        let state = initial;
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
            rows.slice().sort(compare).forEach((tr) => body.append(tr));
            headCells.forEach((th, col) => {
                if (th.classList.contains('sortable')) {
                    th.setAttribute('aria-sort', state && state.col === col ? (state.dir === 'asc' ? 'ascending' : 'descending') : 'none');
                }
            });
            if (remember) {
                if (state) hashState.set('sort', state.col + '.' + state.dir);
                else hashState.delete('sort');
                writeHash();
            }
            table.dispatchEvent(new CustomEvent('rf-sorted', { detail: state }));
        }

        headCells.forEach((th, col) => {
            if (th.dataset.noSort !== undefined) return;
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

        if (remember) {
            const m = /^(\d+)\.(asc|desc)$/.exec(hashState.get('sort') || '');
            if (m && Number(m[1]) < headCells.length) state = { col: Number(m[1]), dir: m[2] };
        }
        apply();
        return (col, dir) => { state = col === null ? null : { col, dir }; apply(); };
    }

    // ── Cut answers (N37): 2 lines in the table; a cut one opens the entry in the panel at that answer ──

    function markCut(scope) {
        scope.querySelectorAll('td.rf-answer > .rf-clamp').forEach((div) => {
            if (div.offsetParent === null) return;
            const cut = div.scrollHeight > div.clientHeight + 1;
            div.parentElement.classList.toggle('rf-cut', cut);
            if (cut) {
                div.setAttribute('role', 'button');
                div.tabIndex = 0;
                div.title = t('COM_REGFORMS_SUBMISSIONS_CUT');
            } else {
                div.removeAttribute('role');
                div.removeAttribute('tabindex');
                div.removeAttribute('title');
            }
        });
    }

    function openAt(td) {
        const row = td.closest('tr.submission-row');
        if (!row || !row.dataset.submissionId) return;
        const head = row.closest('table').tHead.rows[0].cells[Array.from(row.cells).indexOf(td)];
        const label = head.querySelector('.rf-th-text')?.title ?? head.textContent.trim();
        openEntry(Number(row.dataset.submissionId), { answer: label });
    }

    document.addEventListener('click', (e) => {
        const div = e.target.closest('#divisionSubmissionsTable td.rf-cut > .rf-clamp');
        if (div) openAt(div.parentElement);
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const div = e.target.closest?.('#divisionSubmissionsTable td.rf-cut > .rf-clamp');
        if (!div) return;
        e.preventDefault();
        openAt(div.parentElement);
    });

    // ── The side panel: any entry, below the header and the toolbar; nothing in the table moves ──

    const panel = document.getElementById('entryPanel');
    const panelTitle = document.getElementById('entryPanelTitle');
    const panelEyebrow = document.getElementById('entryPanelEyebrow');
    const panelCrumbs = document.getElementById('entryPanelCrumbs');
    const panelBody = document.getElementById('entryPanelBody');
    const divisionTable = document.getElementById('divisionSubmissionsTable');
    let current = null;        // the entry shown
    let request = 0;           // the latest getEntry (an older answer is dropped)

    const rowOf = (id) => divisionTable?.querySelector(`:scope > tbody > tr.submission-row[data-submission-id="${id}"]`);

    // The division row the panel shows (or shows an entry under): marked in place
    function markRow(id) {
        divisionTable?.querySelectorAll(':scope > tbody > tr.rf-current').forEach((tr) => {
            tr.classList.remove('rf-current');
            tr.querySelector('.rf-open-entry')?.setAttribute('aria-expanded', 'false');
        });
        const tr = id ? rowOf(id) : null;
        if (tr) {
            tr.classList.add('rf-current');
            tr.querySelector('.rf-open-entry')?.setAttribute('aria-expanded', 'true');
        }
    }

    function openEntry(id, opts = {}) {
        const mine = ++request;
        const first = panel.hidden;
        panel.hidden = false;
        if (first) {
            panelTitle.textContent = '';
            panelEyebrow.textContent = '';
            panelCrumbs.innerHTML = '';
        }
        panelBody.innerHTML = loading();
        return ajax('getEntry', { submission_id: id })
            .then((data) => {
                if (mine !== request) return;
                render(data, opts);
            })
            .catch((err) => {
                if (mine !== request) return;
                panelBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)} ${escapeHtml(t('COM_REGFORMS_ERR_RELOAD'))}</div>`;
            });
    }

    function closePanel() {
        if (panel.hidden) return;
        request++;
        panel.hidden = true;
        const back = current ? rowOf(current.crumbs.length ? current.crumbs[0].id : current.id) : null;
        current = null;
        markRow(null);
        hashState.delete('entry');
        writeHash();
        back?.querySelector('.rf-open-entry')?.focus();
    }

    document.getElementById('entryPanelClose')?.addEventListener('click', closePanel);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !panel.hidden && !document.querySelector('dialog[open]')) closePanel();
    });

    function answerValue(a) {
        const lines = a.lines || [];
        if (!lines.length) return '<span class="text-muted">&mdash;</span>';
        return lines.length === 1 ? escapeHtml(lines[0]) : '<ul>' + lines.map((l) => `<li>${escapeHtml(l)}</li>`).join('') + '</ul>';
    }

    function render(d, opts) {
        current = d;
        panel.setAttribute('aria-label', d.title);
        panelEyebrow.innerHTML = `<span>${escapeHtml(d.eyebrow)}</span> ${chip('rf-tag', d.role)}${entryChips({ isTest: d.isTest, edited: d.edited })}`;
        panelTitle.textContent = d.title;
        panelCrumbs.innerHTML = d.crumbs.length
            ? d.crumbs.map((c) => `<li><button type="button" class="btn btn-sm btn-link" data-entry-id="${c.id}" title="${escapeHtml(c.title)}">${escapeHtml(c.title)}</button></li>`).join('')
                + `<li aria-current="page" title="${escapeHtml(d.title)}"><span>${escapeHtml(d.title)}</span></li>`
            : '';

        const parts = [];
        // The entry's own actions: words and icons
        parts.push('<div class="rf-entry-actions">'
            + `<a href="${escapeHtml(summaryUrl(d.uuid))}" target="_blank" class="btn btn-sm rf-btn">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_SUMMARY_PAGE'))}</a>`
            + (d.historyCount ? `<button type="button" class="btn btn-sm rf-btn history-btn" data-submission-id="${d.id}"><span class="icon-clock" aria-hidden="true"></span> ${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_HISTORY_N', d.historyCount))}</button>` : '')
            + (d.emailCount ? `<button type="button" class="btn btn-sm rf-btn emails-btn" data-submission-id="${d.id}"><span class="icon-envelope" aria-hidden="true"></span> ${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_EMAILS_N', d.emailCount))}</button>` : '')
            + (config.canDelete ? `<button type="button" class="btn btn-sm rf-btn-danger delete-entry-btn rf-push" data-submission-id="${d.id}" data-ref="${escapeHtml(d.ref)}"><span class="icon-trash" aria-hidden="true"></span> ${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_DELETE_ENTRY'))}</button>` : '')
            + '</div>');

        // Its problems in words (a division entry: those of its row)
        const problems = d.problems ?? config.problems[d.id] ?? [];
        problems.forEach((p) => parts.push(`<div class="rf-problem-line" data-problem="${escapeHtml(p.kind)}">${chip(p.class, p.label)}<span>${escapeHtml(p.text)}</span></div>`));
        parts.push(`<p class="rf-entry-meta">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_CREATED_MODIFIED', d.created, d.modified))}</p>`);

        // Answers in full
        parts.push(`<section class="rf-entry-part"><h3>${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_ANSWERS'))}</h3>`
            + (d.answers.length
                ? '<dl class="rf-entry-answers">' + d.answers.map((a) => `<div class="rf-answer-item" data-answer="${escapeHtml(a.label)}"><dt>${escapeHtml(a.label)}`
                    + (a.changed ? ' ' + chip('rf-tag', t('COM_REGFORMS_SUBMISSIONS_CHANGED'), t('COM_REGFORMS_SUBMISSIONS_CHANGED_TITLE')) : '')
                    + `</dt><dd>${answerValue(a)}</dd></div>`).join('') + '</dl>'
                : `<p class="text-muted">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_NO_ANSWERS'))}</p>`)
            + '</section>');

        // Linked forms: Form · Status · Modified · icon actions
        if (d.linkedForms.length) {
            parts.push(`<section class="rf-entry-part"><h3>${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_LINKED_FORMS'))}</h3><div class="rf-sub-wrap"><table class="rf-sub-table" data-kind="linked">`
                + `<thead><tr><th scope="col">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_FORM'))}</th><th scope="col">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_STATUS'))}</th>`
                + `<th scope="col">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_MODIFIED'))}</th><th scope="col" data-no-sort><span class="visually-hidden">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_ACTIONS'))}</span></th></tr></thead><tbody>`
                + d.linkedForms.map((lf) => {
                    const acts = lf.submitted
                        ? iconButton(t('COM_REGFORMS_SUBMISSIONS_OPEN_HERE'), 'chevron-right', 'rf-btn', `data-entry-id="${lf.submissionId}"`)
                            + iconLink(t('COM_REGFORMS_SUBMISSIONS_SUMMARY_PAGE'), summaryUrl(lf.submissionUuid))
                            + (config.canDelete ? iconButton(t('COM_REGFORMS_SUBMISSIONS_DELETE_ENTRY'), 'trash', 'rf-btn-danger delete-entry-btn', `data-submission-id="${lf.submissionId}" data-ref="${escapeHtml(lf.ref)}"`) : '')
                        : iconLink(t('COM_REGFORMS_SUBMISSIONS_FORM_LINK'), linkedUrl(d.uuid, lf.formDefinitionId));
                    return `<tr data-submission-id="${lf.submissionId ?? ''}"><td data-sort="${escapeHtml(lf.formTitle)}"><div class="rf-sub-name">${escapeHtml(lf.formTitle)}</div>`
                        + `<div class="rf-chips">${lf.submitted ? entryChips(lf) : ''}</div></td>`
                        + `<td data-label="${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_STATUS'))}" data-sort="${lf.submitted ? 1 : 0}">${doneChip(lf.submitted ? 1 : 0, 1, true)}</td>`
                        + `<td class="rf-date"${lf.modifiedText ? ` data-label="${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_MODIFIED'))}"` : ''} data-sort="${escapeHtml(lf.modified ?? '')}">${escapeHtml(lf.modifiedText)}</td>`
                        + `<td class="rf-sub-actions">${acts}</td></tr>`;
                }).join('')
                + '</tbody></table></div></section>');
        }

        // Each sub-form: name · its linked forms' status · Modified · icon actions
        for (const g of d.subFormGroups) {
            parts.push(`<section class="rf-entry-part"><h3>${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_GROUP_N', g.formTitle, g.entries.length))}</h3>`);
            if (!g.entries.length) {
                parts.push(`<p class="text-muted">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_NO_ENTRIES'))}</p></section>`);
                continue;
            }
            parts.push(`<div class="rf-sub-wrap"><table class="rf-sub-table" data-kind="sub-form"><thead><tr><th scope="col">${escapeHtml(g.nameLabel)}</th>`
                + g.linkedForms.map((lf) => `<th scope="col">${escapeHtml(lf.title)}</th>`).join('')
                + `<th scope="col">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_MODIFIED'))}</th><th scope="col" data-no-sort><span class="visually-hidden">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_ACTIONS'))}</span></th></tr></thead><tbody>`
                + g.entries.map((en) => `<tr data-submission-id="${en.id}"><td data-sort="${escapeHtml(en.name)}"><div class="rf-sub-name">${escapeHtml(en.name)}</div><div class="rf-chips">${entryChips(en)}</div></td>`
                    + g.linkedForms.map((lf) => {
                        const c = en.linked[lf.id] || { done: 0, expected: 0 };
                        return `<td data-label="${escapeHtml(lf.title)}" data-sort="${c.expected ? (c.done / c.expected).toFixed(6) : ''}">${doneChip(c.done, c.expected, lf.single)}</td>`;
                    }).join('')
                    + `<td class="rf-date" data-label="${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_COL_MODIFIED'))}" data-sort="${escapeHtml(en.modified)}">${escapeHtml(en.modifiedText)}</td>`
                    + '<td class="rf-sub-actions">' + iconButton(t('COM_REGFORMS_SUBMISSIONS_OPEN_HERE'), 'chevron-right', 'rf-btn', `data-entry-id="${en.id}"`)
                    + iconLink(t('COM_REGFORMS_SUBMISSIONS_SUMMARY_PAGE'), summaryUrl(en.uuid))
                    + (config.canDelete ? iconButton(t('COM_REGFORMS_SUBMISSIONS_DELETE_ENTRY'), 'trash', 'rf-btn-danger delete-entry-btn', `data-submission-id="${en.id}" data-ref="${escapeHtml(en.ref)}"`) : '')
                    + '</td></tr>').join('')
                + '</tbody></table></div></section>');
        }

        panelBody.innerHTML = parts.join('');
        panelBody.scrollTop = 0;
        panelBody.querySelectorAll('table.rf-sub-table').forEach((table) => sortable(table, { initial: { col: 0, dir: 'asc' } }));

        markRow(d.crumbs.length ? d.crumbs[0].id : d.id);
        hashState.set('entry', String(d.id));
        writeHash();

        const item = opts.answer ? Array.from(panelBody.querySelectorAll('.rf-answer-item')).find((el) => el.dataset.answer === opts.answer) : null;
        if (item) {
            item.scrollIntoView({ block: 'center' });
            item.classList.remove('rf-answer-target');
            void item.offsetWidth;   // restart the highlight
            item.classList.add('rf-answer-target');
        }
        if (opts.focus !== false) panelTitle.focus({ preventScroll: true });
    }

    // Buttons in the table and the panel
    document.addEventListener('click', (e) => {
        const open = e.target.closest('#divisionSubmissionsTable .rf-open-entry');
        if (open) {
            openEntry(Number(open.closest('tr').dataset.submissionId));
            return;
        }
        const go = e.target.closest('#entryPanel [data-entry-id]');
        if (go) {
            openEntry(Number(go.dataset.entryId));
            return;
        }
        const del = e.target.closest('#entryPanel .delete-entry-btn');
        if (del) confirmDelete(Number(del.dataset.submissionId), del.dataset.ref);
        const hist = e.target.closest('#entryPanel .history-btn');
        if (hist) showHistoryDialog(Number(hist.dataset.submissionId));
        const mail = e.target.closest('#entryPanel .emails-btn');
        if (mail) showEmailsDialog(Number(mail.dataset.submissionId));
    });

    // ── Filters (division table, client-side; plan Phase 7, U4/U6) ──
    // Every row is on the page, so a filter hides rows. Keys (also in the hash): q (text anywhere in the row),
    // status (team status), linked-<form id> (done | missing: rows without anything to submit match neither),
    // field + answer (a choice question's answer; Checkboxes hold several), test (hide | only), email (failed | bounced |
    // not-notified | notified), edited (yes | no), problem (any | a kind). All but Search and Status sit behind More filters.

    function initFilters(table, sortTo) {
        const wrap = document.getElementById('submissionFilters');
        if (!wrap) return;
        const controls = Array.from(wrap.querySelectorAll('[data-filter-key]'));
        const more = document.getElementById('filterMore');
        const morePanel = document.getElementById('filterMorePanel');
        const moreCount = document.getElementById('filterMoreCount');
        const colOf = {};
        Array.from(table.tHead.rows[0].cells).forEach((th, i) => {
            if (th.dataset.colKey) colOf[th.dataset.colKey] = i;
            if (th.dataset.colAlias) colOf[th.dataset.colAlias] = i;
        });
        const rows = Array.from(table.tBodies[0].rows);
        const question = document.getElementById('filterQuestion');
        const answer = document.getElementById('filterAnswer');
        const count = document.getElementById('filterCount');

        more?.addEventListener('click', () => {
            morePanel.hidden = !morePanel.hidden;
            more.setAttribute('aria-expanded', String(!morePanel.hidden));
        });

        // Sort by (for cards, which have no headers): the ID, Status, each linked form, Modified (newest first)
        const sortBy = document.getElementById('sortBy');
        if (sortBy) {
            sortBy.add(new Option(t('COM_REGFORMS_SUBMISSIONS_SORT_FORM_ORDER'), ''));
            Array.from(table.tHead.rows[0].cells).forEach((th, i) => {
                const key = th.dataset.colKey || '';
                if (key === 'id' || key === 'status' || key.startsWith('linked-')) sortBy.add(new Option(th.textContent.trim(), i + '.asc'));
                if (key === 'modified') sortBy.add(new Option(th.textContent.trim(), i + '.desc'));
            });
            sortBy.addEventListener('change', () => {
                const [col, dir] = sortBy.value.split('.');
                sortTo(sortBy.value ? Number(col) : null, dir);
            });
            table.addEventListener('rf-sorted', (e) => {
                const v = e.detail ? e.detail.col + '.' + e.detail.dir : '';
                sortBy.value = Array.from(sortBy.options).some((o) => o.value === v) ? v : '';
            });
            const s = hashState.get('sort') || '';
            sortBy.value = Array.from(sortBy.options).some((o) => o.value === s) ? s : '';
        }

        function fillAnswers() {
            if (!question || !answer) return;
            const field = (config.choiceFields || []).find((f) => String(f.id) === question.value);
            const keep = answer.value;
            answer.replaceChildren(new Option(t('COM_REGFORMS_SUBMISSIONS_ANY_ANSWER'), ''));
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
            if (v.edited === 'yes' && !tr.dataset.edited) return false;
            if (v.edited === 'no' && tr.dataset.edited) return false;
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
                const text = td ? (td.dataset.sort ?? td.textContent).trim() : '';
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
            });
            if (count) count.textContent = t('COM_REGFORMS_SUBMISSIONS_SHOWING', shown, rows.length);
            const active = controls.filter((c) => c.value && morePanel?.contains(c) && c !== answer).length;
            if (moreCount) {
                moreCount.hidden = !active;
                moreCount.textContent = String(active);
            }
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
            const tr = rowOf(btn.dataset.submissionId);
            if (!tr) return;
            if (tr.classList.contains('regforms-hidden')) set(new URLSearchParams());
            tr.scrollIntoView({ block: 'center', behavior: 'smooth' });
            tr.classList.remove('rf-row-target');
            void tr.offsetWidth;   // restart the highlight
            tr.classList.add('rf-row-target');
            tr.querySelector('.rf-open-entry')?.focus({ preventScroll: true });
        }));
        document.querySelectorAll('.stat-filter-btn').forEach((btn) => btn.addEventListener('click', () => {
            set(new URLSearchParams(btn.dataset.filter));
            wrap.scrollIntoView({ block: 'start' });
        }));
        set(hashState);
    }

    if (divisionTable) {
        const sortTo = sortable(divisionTable, { remember: true });
        initFilters(divisionTable, sortTo);
        markCut(divisionTable);
        let resizeTimer = null;
        window.addEventListener('resize', () => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => markCut(divisionTable), 150);
        });
    }
    // The entry of a copied link or a reload
    if (/^\d+$/.test(hashState.get('entry') || '')) openEntry(Number(hashState.get('entry')), { focus: false });

    // ── Delete (entry + everything under it), naming the entry (P41) ──

    const deleteDialog = document.getElementById('deleteDialog');
    const deleteDialogTitle = document.getElementById('deleteDialogTitle');
    const deleteDialogBody = document.getElementById('deleteDialogBody');
    const deleteDialogConfirm = document.getElementById('deleteDialogConfirm');
    let pendingDeleteId = null;

    document.getElementById('deleteDialogClose')?.addEventListener('click', () => deleteDialog.close());
    document.getElementById('deleteDialogCancel')?.addEventListener('click', () => deleteDialog.close());

    function confirmDelete(submissionId, ref) {
        pendingDeleteId = submissionId;
        deleteDialogConfirm.disabled = true;
        deleteDialogTitle.textContent = t('COM_REGFORMS_SUBMISSIONS_DELETE_NAMED', ref);
        deleteDialogBody.innerHTML = loading();
        deleteDialog.showModal();

        ajax('deleteEntryPreview', { submission_id: submissionId })
            .then(data => {
                const items = Object.entries(data.summary)
                    .map(([title, n]) => `<li>${n} &times; ${escapeHtml(title)}</li>`).join('');
                deleteDialogBody.innerHTML = `<p>${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_DELETE_BODY', ref))}</p>`
                    + `<ul class="delete-summary">${items}</ul><p class="mb-0">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_DELETE_UNDONE'))}</p>`;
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
                if (!json.success) throw new Error(json.message || t('COM_REGFORMS_ERR_REQUEST_FAILED'));
                // The panel comes back on the entry above the one deleted (none when it was the division entry)
                if (current && current.id === pendingDeleteId) {
                    if (current.crumbs.length) hashState.set('entry', String(current.crumbs[current.crumbs.length - 1].id));
                    else hashState.delete('entry');
                    writeHash();
                }
                window.location.reload();
            })
            .catch(err => {
                deleteDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)} ${escapeHtml(t('COM_REGFORMS_ERR_RELOAD'))}</div>`;
            });
    });

    // ── History Dialog (#81) ──

    const historyDialog = document.getElementById('historyDialog');
    const historyDialogBody = document.getElementById('historyDialogBody');

    document.getElementById('historyDialogClose')?.addEventListener('click', () => historyDialog.close());
    document.getElementById('historyDialogCloseBtn')?.addEventListener('click', () => historyDialog.close());

    /** Newest first: When · Question · Before → After · By. No answer shows as an em dash. */
    function renderHistory(rows) {
        const cell = (v) => v === null || v === '' ? '<span class="text-muted">\u2014</span>' : escapeHtml(v);
        const head = ['WHEN', 'QUESTION', 'BEFORE', 'AFTER', 'BY'].map((k) => `<th>${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_HISTORY_' + k))}</th>`).join('');
        let html = `<div class="table-responsive"><table class="table table-sm rf-rows-middle rf-history-table mb-0"><thead><tr>${head}</tr></thead><tbody>`;
        for (const r of rows) {
            html += `<tr><td class="small rf-date">${escapeHtml(r.whenText)}</td><td>${escapeHtml(r.field)}</td>`
                + `<td>${cell(r.before)}</td><td>${cell(r.after)}</td><td class="small">${escapeHtml(r.by)}</td></tr>`;
        }
        return html + '</tbody></table></div>';
    }

    function showHistoryDialog(submissionId) {
        historyDialogBody.innerHTML = loading();
        historyDialog.showModal();
        ajax('getHistory', { submission_id: submissionId })
            .then(rows => {
                historyDialogBody.innerHTML = rows && rows.length ? renderHistory(rows) : `<p class="text-muted">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_NO_CHANGES'))}</p>`;
            })
            .catch(err => {
                historyDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
            });
    }

    // ── Emails Dialog (U8: the entry's email log) ──

    const emailsDialog = document.getElementById('emailsDialog');
    const emailsDialogBody = document.getElementById('emailsDialogBody');

    document.getElementById('emailsDialogClose')?.addEventListener('click', () => emailsDialog.close());
    document.getElementById('emailsDialogCloseBtn')?.addEventListener('click', () => emailsDialog.close());

    const emailResult = (status) => ({
        sent: chip('rf-done', t('COM_REGFORMS_SUBMISSIONS_EMAIL_SENT')),
        failed: chip('rf-error', t('COM_REGFORMS_SUBMISSIONS_EMAIL_FAILED')),
        no_recipient: chip('rf-pending', t('COM_REGFORMS_SUBMISSIONS_EMAIL_NO_ADDRESS'), t('COM_REGFORMS_SUBMISSIONS_EMAIL_NO_ADDRESS_TITLE')),
    })[status] || escapeHtml(status);
    const addressKind = (kind) => ({ fixed: t('COM_REGFORMS_SUBMISSIONS_EMAIL_FIXED'), tournament: t('COM_REGFORMS_SUBMISSIONS_EMAIL_TOURNAMENT_BCC') })[kind] || '';

    /** One address of an email: To/BCC, where it came from, and its bounce (red until someone was told, amber when notified) */
    function renderAddress(a) {
        const how = [a.bcc ? t('COM_REGFORMS_SUBMISSIONS_EMAIL_BCC') : '', addressKind(a.kind)].filter(Boolean).join(', ');
        let html = `<span class="d-block rf-email-address">${escapeHtml(a.address)}${how ? ` <span class="text-muted">(${escapeHtml(how)})</span>` : ''}`;
        if (a.bounce) {
            html += ' ' + chip(`rf-${a.bounce.notified ? 'pending' : 'error'} regforms-bounce`, t(a.bounce.notified ? 'COM_REGFORMS_SUBMISSIONS_BOUNCED_NOTIFIED' : 'COM_REGFORMS_SUBMISSIONS_BOUNCED'))
                + `<span class="d-block small">${escapeHtml(a.bounce.whenText)}${a.bounce.reason ? ' · ' + escapeHtml(a.bounce.reason) : ''} · ${escapeHtml(a.bounce.notice)}</span>`;
        }
        return html + '</span>';
    }

    /** Newest first: When · How · Subject · To · Result · By */
    function renderEmails(rows) {
        const head = ['WHEN', 'HOW', 'SUBJECT', 'TO', 'RESULT', 'BY'].map((k) => `<th>${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_EMAILS_' + k))}</th>`).join('');
        let html = `<div class="table-responsive"><table class="table table-sm rf-rows-middle rf-history-table rf-emails-table mb-0"><thead><tr>${head}</tr></thead><tbody>`;
        for (const r of rows) {
            const result = emailResult(r.status)
                + (r.error ? `<span class="d-block small">${escapeHtml(r.error)}</span>` : '')
                + (r.notice ? `<span class="d-block small regforms-email-notice">${escapeHtml(r.notice.charAt(0).toUpperCase() + r.notice.slice(1))}</span>` : '');
            // Per address from 1.36.0; older rows have the To line only
            let to = (r.addresses || []).length ? r.addresses.map(renderAddress).join('')
                : (r.to ? escapeHtml(r.to) : '<span class="text-muted">\u2014</span>');
            for (const rep of (r.reports || [])) {
                to += `<span class="d-block">${chip('rf-error regforms-bounce', t('COM_REGFORMS_SUBMISSIONS_BOUNCE_REPORT'))}`
                    + `<span class="d-block small">${escapeHtml(rep.whenText)} · ${escapeHtml(rep.address ? t('COM_REGFORMS_SUBMISSIONS_BOUNCE_NOT_SENT_TO', rep.address) + (rep.reason ? ': ' + rep.reason : '') : rep.reason)}</span></span>`;
            }
            const subject = escapeHtml(r.subject) + (r.about ? `<span class="d-block small text-muted">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_EMAIL_ABOUT', r.about))}</span>` : '');
            html += `<tr><td class="small rf-date">${escapeHtml(r.whenText)}</td><td class="small">${escapeHtml(r.how)}</td>`
                + `<td>${subject}</td><td class="small">${to}</td><td>${result}</td><td class="small">${escapeHtml(r.by || '')}</td></tr>`;
        }
        return html + '</tbody></table></div>';
    }

    function showEmailsDialog(submissionId) {
        emailsDialogBody.innerHTML = loading();
        emailsDialog.showModal();
        ajax('getEmails', { submission_id: submissionId })
            .then(rows => {
                emailsDialogBody.innerHTML = rows && rows.length ? renderEmails(rows) : `<p class="text-muted">${escapeHtml(t('COM_REGFORMS_SUBMISSIONS_NO_EMAILS'))}</p>`;
            })
            .catch(err => {
                emailsDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
            });
    }

    // ── CSV Export Dialog: the forms by name and role (P42) ──

    const exportDialog = document.getElementById('exportDialog');
    const formTreeContainer = document.getElementById('formTreeContainer');
    const btnExportCsv = document.getElementById('btnExportCsv');
    const btnDownloadCsv = document.getElementById('btnDownloadCsv');

    document.getElementById('exportDialogClose')?.addEventListener('click', () => exportDialog.close());
    document.getElementById('exportDialogCloseBtn')?.addEventListener('click', () => exportDialog.close());

    function renderFormTree(nodes) {
        return '<ul>' + nodes.map((node) => `<li class="mb-1"><label><input type="checkbox" class="form-check-input form-tree-checkbox" value="${node.id}" checked> `
            + `${escapeHtml(node.title)} ${chip('rf-tag', node.role)}</label>${node.children && node.children.length ? renderFormTree(node.children) : ''}</li>`).join('') + '</ul>';
    }

    btnExportCsv?.addEventListener('click', () => {
        formTreeContainer.innerHTML = renderFormTree(config.formTree);
        // Ticking a form ticks the forms under it
        formTreeContainer.querySelectorAll('.form-tree-checkbox').forEach(cb => {
            cb.addEventListener('change', () => {
                cb.closest('li').querySelectorAll('.form-tree-checkbox').forEach(d => { d.checked = cb.checked; });
            });
        });
        exportDialog.showModal();
    });

    btnDownloadCsv?.addEventListener('click', () => {
        const formIds = Array.from(formTreeContainer.querySelectorAll('.form-tree-checkbox:checked')).map(cb => parseInt(cb.value));
        if (formIds.length === 0) {
            RegForms.AdminDialog.alert({ title: t('COM_REGFORMS_EXPORT_NO_FORM_TITLE'), text: t('COM_REGFORMS_EXPORT_NO_FORM') });
            return;
        }
        // Submit via a hidden POST form (CSRF token)
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = 'index.php';
        form.classList.add('regforms-hidden');
        const fields = {
            option: 'com_regforms',
            task: 'submissions.exportCsv',
            tournament_id: config.tournamentId,
            form_ids: JSON.stringify(formIds),
            include_metadata: document.getElementById('includeMetadataCheckbox')?.checked ? 1 : 0,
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

    // ── CSV Import Dialog ──

    const importDialog = document.getElementById('importDialog');
    const btnImportCsv = document.getElementById('btnImportCsv');
    if (btnImportCsv && importDialog) {
        btnImportCsv.addEventListener('click', () => importDialog.showModal());
        document.getElementById('importDialogClose')?.addEventListener('click', () => importDialog.close());
        document.getElementById('importDialogCloseBtn')?.addEventListener('click', () => importDialog.close());
    }
});
