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

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str ?? '';
        return div.innerHTML;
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
                if (!json.success) throw new Error(json.message || 'Request failed');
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

    function formatDate(iso) {
        if (!iso) return '';
        const d = new Date(iso.replace(' ', 'T') + 'Z');
        if (isNaN(d)) return escapeHtml(iso);
        return d.toLocaleString();
    }

    function linkedBadge(completed, expected) {
        if (expected === 0) return '<span class="text-muted">&mdash;</span>';
        const mismatch = completed < expected;
        const cls = mismatch ? 'rf-pending' : 'rf-done';
        return `<span class="badge rf-chip ${cls}">${completed}/${expected}</span>`;
    }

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
                const testHtml = lf.submitted && lf.isTest ? ' ' + TEST_BADGE : '';
                const delHtml = lf.submitted ? ' ' + historyButton(lf.submissionId, lf.historyCount) + deleteButton(lf.submissionId) : '';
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
                parts.push('<th class="w-1"></th>');
                parts.push('<th class="text-center">Linked</th>');
                for (const f of group.fields) {
                    parts.push(`<th>${escapeHtml(f.label)}</th>`);
                }
                parts.push('<th class="text-center">Sub-forms</th>');
                parts.push('<th>Created</th>');
                parts.push('<th>Modified</th>');
                parts.push('<th class="text-center">Actions</th>');
                parts.push('</tr></thead><tbody>');

                for (const entry of group.entries) {
                    parts.push(`<tr class="submission-row" data-submission-id="${entry.id}" data-uuid="${escapeHtml(entry.uuid)}">`);
                    parts.push(`<td class="text-center">
                        <button type="button" class="btn btn-sm btn-link rf-toggle toggle-expand p-0" title="Expand">
                            <span class="icon-chevron-right toggle-icon" aria-hidden="true"></span>
                        </button>
                        ${entry.isTest ? TEST_BADGE : ''}
                    </td>`);
                    parts.push(`<td class="text-center">${linkedBadge(entry.linkedCompleted, entry.linkedExpected)}</td>`);
                    for (const f of group.fields) {
                        parts.push(`<td>${escapeHtml(entry.values[f.label] ?? '')}</td>`);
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

    function handleToggle(btn) {
        const row = btn.closest('.submission-row');
        const submissionId = row.dataset.submissionId;
        const uuid = row.dataset.uuid;
        const icon = btn.querySelector('.toggle-icon');
        const nextRow = row.nextElementSibling;

        // If already expanded, toggle visibility
        if (nextRow && nextRow.classList.contains('expanded-row')) {
            const isHidden = nextRow.classList.contains('regforms-hidden');
            nextRow.classList.toggle('regforms-hidden');
            icon.className = isHidden ? 'icon-chevron-down toggle-icon' : 'icon-chevron-right toggle-icon';
            return;
        }

        // If cached, insert from cache
        if (childCache[submissionId]) {
            insertExpandedRow(row, childCache[submissionId], uuid);
            icon.className = 'icon-chevron-down toggle-icon';
            return;
        }

        // Fetch via AJAX
        icon.className = 'spinner-border spinner-border-sm toggle-icon';
        ajax('getChildren', { submission_id: submissionId })
            .then(data => {
                childCache[submissionId] = data;
                insertExpandedRow(row, data, uuid);
                icon.className = 'icon-chevron-down toggle-icon';
            })
            .catch(err => {
                icon.className = 'icon-chevron-right toggle-icon';
                alert('Failed to load children: ' + err.message);
            });
    }

    function insertExpandedRow(afterRow, data, uuid) {
        const colCount = afterRow.children.length;

        const expandedTr = document.createElement('tr');
        expandedTr.className = 'expanded-row';
        const td = document.createElement('td');
        td.colSpan = colCount;
        td.className = 'expanded-cell';
        td.innerHTML = renderChildren(data, uuid);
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

        // Bind view-values buttons
        expandedTr.querySelectorAll('.view-values-btn').forEach(vBtn => {
            vBtn.addEventListener('click', () => showValuesDialog(parseInt(vBtn.dataset.submissionId), vBtn.dataset.submissionUuid));
        });
    }

    // Bind root-level toggle buttons
    document.querySelectorAll('#rootSubmissionsTable .toggle-expand').forEach(btn => {
        btn.addEventListener('click', () => handleToggle(btn));
    });

    // ── Sorting (root table, client-side) ───────────────────────
    // All root rows are on the page, so sorting is a reorder in the browser. An expanded
    // row stays directly under its parent. State lives in the URL hash (#sort=<column>.<asc|desc>).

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
            const hash = state ? '#sort=' + state.col + '.' + state.dir : '';
            history.replaceState(null, '', location.pathname + location.search + hash);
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

        const m = /^#sort=(\d+)\.(asc|desc)$/.exec(location.hash);
        if (m && Number(m[1]) > 0 && Number(m[1]) < lastCol) state = { col: Number(m[1]), dir: m[2] };
        apply();
    }

    const rootTable = document.getElementById('rootSubmissionsTable');
    if (rootTable) initSorting(rootTable);

    // ── Delete (entry + everything under it) ─────────────────────

    const deleteDialog = document.getElementById('deleteDialog');
    const deleteDialogBody = document.getElementById('deleteDialogBody');
    const deleteDialogConfirm = document.getElementById('deleteDialogConfirm');
    let pendingDeleteId = null;

    document.getElementById('deleteDialogClose')?.addEventListener('click', () => deleteDialog.close());
    document.getElementById('deleteDialogCancel')?.addEventListener('click', () => deleteDialog.close());

    document.querySelectorAll('#rootSubmissionsTable > tbody > tr > td > .history-btn').forEach(btn => {
        btn.addEventListener('click', () => showHistoryDialog(parseInt(btn.dataset.submissionId)));
    });

    document.querySelectorAll('#rootSubmissionsTable > tbody > tr > td > .delete-entry-btn').forEach(btn => {
        btn.addEventListener('click', () => confirmDelete(parseInt(btn.dataset.submissionId)));
    });

    function confirmDelete(submissionId) {
        pendingDeleteId = submissionId;
        deleteDialogConfirm.disabled = true;
        deleteDialogBody.innerHTML = '<div class="text-center"><span class="spinner-border spinner-border-sm"></span> Loading...</div>';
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
                if (!json.success) throw new Error(json.message || 'Delete failed');
                window.location.reload();
            })
            .catch(err => {
                deleteDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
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
        valuesDialogBody.innerHTML = '<div class="text-center"><span class="spinner-border spinner-border-sm"></span> Loading...</div>';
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
        historyDialogBody.innerHTML = '<div class="text-center"><span class="spinner-border spinner-border-sm"></span> Loading...</div>';
        historyDialog.showModal();
        ajax('getHistory', { submission_id: submissionId })
            .then(rows => {
                historyDialogBody.innerHTML = rows && rows.length ? renderHistory(rows) : '<p class="text-muted">No changes recorded.</p>';
            })
            .catch(err => {
                historyDialogBody.innerHTML = `<div class="alert alert-danger">${escapeHtml(err.message)}</div>`;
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
            const typeLabel = node.relationshipType !== 'root'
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
                alert('Please select at least one form to export.');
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
