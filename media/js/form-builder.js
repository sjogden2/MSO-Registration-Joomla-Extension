/**
 * Admin Form Builder — drag-and-drop reordering for fields and form definitions.
 */
document.addEventListener('DOMContentLoaded', () => {

    const scriptOptions = Joomla.getOptions('com_regforms') || {};
    const baseUrl = scriptOptions.baseUrl || 'index.php?option=com_regforms';

    /**
     * Generic drag-and-drop reorder for a list container.
     * @param {HTMLElement} container - The list element
     * @param {string} rowSelector - CSS selector for draggable rows
     * @param {string} idAttr - Dataset attribute holding the item ID
     * @param {string} paramName - URL param name for the IDs array
     * @param {string} task - Joomla task for the AJAX call
     * @param {string} token - CSRF token name
     */
    function initDragDrop(container, rowSelector, idAttr, paramName, task, token) {
        // Hidden tournament: the page is read-only (data-locked, or inside the locked fieldset)
        if (container.dataset.locked || container.closest('fieldset[disabled]')) return;
        let draggedEl = null;

        container.addEventListener('dragstart', (e) => {
            const row = e.target.closest(rowSelector);
            if (!row) return;
            draggedEl = row;
            row.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move';
        });

        container.addEventListener('dragend', () => {
            if (draggedEl) {
                draggedEl.classList.remove('dragging');
                draggedEl = null;
            }
        });

        container.addEventListener('dragover', (e) => {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            const target = e.target.closest(rowSelector);
            if (target && target !== draggedEl) {
                const rect = target.getBoundingClientRect();
                const midY = rect.top + rect.height / 2;
                if (e.clientY < midY) {
                    container.insertBefore(draggedEl, target);
                } else {
                    container.insertBefore(draggedEl, target.nextSibling);
                }
            }
        });

        container.addEventListener('drop', (e) => {
            e.preventDefault();
            const ids = Array.from(container.querySelectorAll(rowSelector))
                .map(row => row.dataset[idAttr]);

            const formData = new URLSearchParams();
            ids.forEach(id => formData.append(paramName + '[]', id));
            formData.append(token, 1);

            fetch(baseUrl + '&task=' + task + '&format=json', {
                method: 'POST',
                body: formData,
            })
            .then(r => RegForms.parseJsonResponse(r))
            .then(json => {
                // Refused (e.g. a question moved above the one its show rule depends on): say why, show the stored order
                if (!json.success) {
                    alert(json.message || 'The new order was not saved.');
                    window.location.reload();
                }
            })
            .catch(err => console.error('Reorder error:', err));
        });

        container.querySelectorAll(rowSelector).forEach(row => {
            row.draggable = true;
        });
    }

    // --- Form Fields drag-and-drop (on form definition edit page) ---
    const fieldsList = document.getElementById('formFieldsList');
    if (fieldsList) {
        const token = fieldsList.dataset.token;
        initDragDrop(fieldsList, '.field-row', 'fieldId', 'field_ids', 'formfields.reorder', token);

        // Delete field buttons
        fieldsList.querySelectorAll('.field-delete-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const fieldId = btn.dataset.fieldId;
                if (!confirm('Are you sure you want to delete this field?')) return;

                // First attempt without confirm_data_loss: the server refuses if answers exist and
                // reports how many, so the admin confirms the data loss explicitly.
                const sendDelete = (confirmDataLoss) => {
                    const formData = new URLSearchParams();
                    formData.append('field_id', fieldId);
                    formData.append(token, 1);
                    if (confirmDataLoss) formData.append('confirm_data_loss', '1');

                    return fetch(baseUrl + '&task=formfields.deleteField&format=json', {
                        method: 'POST',
                        body: formData,
                    }).then(r => RegForms.parseJsonResponse(r));
                };

                sendDelete(false)
                .then(json => {
                    if (!json.success && json.data?.needsConfirmation) {
                        const n = json.data.answerCount;
                        const refs = json.data.references || [];
                        const parts = [];
                        if (n > 0) {
                            parts.push('This field has ' + n + ' saved answer(s) in existing submissions.\n\nDeleting the field PERMANENTLY DELETES those answers.');
                        }
                        if (refs.length) {
                            parts.push('These references will stop working:\n' + refs.map((r) => '• ' + r.where + ': ' + r.what).join('\n'));
                        }
                        if (!confirm(parts.join('\n\n') + '\n\nContinue?')) {
                            return null;
                        }
                        return sendDelete(true);
                    }
                    return json;
                })
                .then(json => {
                    if (!json) return;
                    if (json.success) {
                        btn.closest('.field-row').remove();
                    } else {
                        alert('Delete failed: ' + json.message);
                    }
                })
                .catch(err => alert('Delete error: ' + err.message));
            });
        });
    }

    // --- Email Template delete buttons (on form definition edit page) ---
    document.querySelectorAll('.email-template-delete-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const templateId = btn.dataset.templateId;
            if (!confirm('Are you sure you want to delete this email template?')) return;

            const token = document.querySelector('#formFieldsList')?.dataset.token || '';

            const formData = new URLSearchParams();
            formData.append('template_id', templateId);
            if (token) formData.append(token, 1);

            fetch(baseUrl + '&task=emailtemplate.deleteTemplate&format=json', {
                method: 'POST',
                body: formData,
            })
            .then(r => RegForms.parseJsonResponse(r))
            .then(json => {
                if (json.success) {
                    btn.closest('.email-template-row').remove();
                } else {
                    alert('Delete failed: ' + json.message);
                }
            })
            .catch(err => alert('Delete error: ' + err.message));
        });
    });

    // --- Email template duplicate ---
    document.querySelectorAll('.email-template-duplicate-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const templateId = btn.dataset.templateId;

            const token = document.querySelector('#formFieldsList')?.dataset.token || '';

            const formData = new URLSearchParams();
            formData.append('template_id', templateId);
            if (token) formData.append(token, 1);

            fetch(baseUrl + '&task=emailtemplate.duplicateTemplate&format=json', {
                method: 'POST',
                body: formData,
            })
            .then(r => RegForms.parseJsonResponse(r))
            .then(json => {
                if (json.success) {
                    // Redirect to edit the new copy
                    window.location.href = baseUrl + '&task=emailtemplate.edit&id=' + json.data.newId;
                } else {
                    alert('Duplicate failed: ' + json.message);
                }
            })
            .catch(err => alert('Duplicate error: ' + err.message));
        });
    });

    // --- Form Definitions drag-and-drop (on tournament edit page) ---
    const formDefsList = document.getElementById('formDefinitionsList');
    if (formDefsList) {
        const token = formDefsList.dataset.token;
        initDragDrop(formDefsList, '.form-def-row', 'formDefId', 'form_def_ids', 'formdefinitions.reorder', token);
        initDeleteForm(formDefsList, token);
    }

    /**
     * Delete form (tournament editor): the dialog shows what goes and which references break
     * (formdefinitions.deleteFormPreview); Delete is enabled only when the typed text equals the title.
     */
    function initDeleteForm(list, token) {
        const dialog = document.getElementById('deleteFormDialog');
        if (!dialog) return;
        const body = document.getElementById('deleteFormDialogBody');
        const group = document.getElementById('deleteFormConfirmGroup');
        const input = document.getElementById('deleteFormConfirmInput');
        const confirmBtn = document.getElementById('deleteFormConfirm');
        let formId = 0;
        let title = null;

        const el = (tag, text, cls) => {
            const e = document.createElement(tag);
            if (text !== undefined) e.textContent = text;
            if (cls) e.className = cls;
            return e;
        };
        const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many);
        const showError = (message) => {
            body.replaceChildren(el('div', message, 'alert alert-danger mb-0'));
            group.classList.add('regforms-hidden');
            confirmBtn.disabled = true;
        };

        dialog.querySelectorAll('[data-dialog-close]').forEach((b) => b.addEventListener('click', () => dialog.close()));
        input.addEventListener('input', () => { confirmBtn.disabled = title === null || input.value !== title; });

        list.addEventListener('click', (e) => {
            const btn = e.target.closest('.form-def-delete-btn');
            if (!btn) return;
            formId = btn.dataset.formDefId;
            title = null;
            input.value = '';
            confirmBtn.disabled = true;
            group.classList.add('regforms-hidden');
            body.replaceChildren(el('p', 'Loading…', 'text-muted mb-0'));
            dialog.showModal();

            fetch(baseUrl + '&task=formdefinitions.deleteFormPreview&format=json&form_id=' + encodeURIComponent(formId) + '&' + token + '=1')
                .then((r) => RegForms.parseJsonResponse(r))
                .then((json) => {
                    if (!json.success) throw new Error(json.message);
                    const d = json.data;
                    const c = d.counts;
                    const nodes = [];
                    const intro = el('p');
                    intro.append('This permanently deletes ', el('strong', d.title));
                    intro.append(c.forms > 1 ? ' and the ' + plural(c.forms - 1, 'form', 'forms') + ' beneath it:' : ':');
                    nodes.push(intro);
                    const what = el('ul');
                    if (c.forms > 1) {
                        what.append(el('li', d.forms.map((f) => f.title).join(', ')));
                    }
                    what.append(el('li', plural(c.fields, 'field', 'fields') + ', ' + plural(c.templates, 'email template', 'email templates')));
                    const entries = el('li');
                    const n = el('strong', plural(c.submissions, 'entry', 'entries'));
                    entries.append(n, ' with all their answers' + (c.testSubmissions ? ' (and ' + plural(c.testSubmissions, 'test entry', 'test entries') + ')' : ''));
                    what.append(entries);
                    nodes.push(what);
                    // Show rules (#6) of questions that stay depend on its questions: refused, nothing to confirm
                    if (d.refusals && d.refusals.length) {
                        nodes.push(el('p', 'It cannot be deleted: these questions in forms that stay are shown only for answers to its questions. '
                            + 'Change or remove their show rules first.', 'mb-1'));
                        const ul = el('ul', undefined, 'delete-form-refusals mb-0');
                        d.refusals.forEach((r) => ul.append(el('li', r)));
                        nodes.push(ul);
                        body.replaceChildren(...nodes);
                        return;
                    }
                    if (d.references.length) {
                        nodes.push(el('p', 'These references in forms that stay will stop working; fix them after deleting:', 'mb-1'));
                        const refs = el('ul', undefined, 'delete-form-references');
                        d.references.forEach((r) => {
                            const li = el('li');
                            // placeholders and recipients are code; schedule refs are words
                            li.append(r.where + ': ', /\[\[|^recipient /.test(r.what) ? el('code', r.what) : r.what);
                            refs.append(li);
                        });
                        nodes.push(refs);
                    } else {
                        nodes.push(el('p', 'No other form refers to it.', 'text-muted'));
                    }
                    nodes.push(el('p', 'This cannot be undone.', 'mb-0'));
                    body.replaceChildren(...nodes);
                    title = d.title;
                    document.getElementById('deleteFormConfirmTitle').textContent = d.title;
                    group.classList.remove('regforms-hidden');
                    input.focus();
                })
                .catch((err) => showError(err.message));
        });

        confirmBtn.addEventListener('click', () => {
            confirmBtn.disabled = true;
            const formData = new URLSearchParams();
            formData.append('form_id', formId);
            formData.append('confirm_title', input.value);
            formData.append(token, 1);
            fetch(baseUrl + '&task=formdefinitions.deleteForm&format=json', { method: 'POST', body: formData })
                .then((r) => RegForms.parseJsonResponse(r))
                .then((json) => {
                    if (!json.success) throw new Error(json.message);
                    // Remove the row and the rows beneath it (deeper rows that follow it)
                    const row = list.querySelector(`.form-def-row[data-form-def-id="${CSS.escape(String(formId))}"]`);
                    const depth = (r) => parseInt(getComputedStyle(r).getPropertyValue('--rf-depth'), 10) || 0;
                    const own = depth(row);
                    let next = row.nextElementSibling;
                    while (next && next.matches('.form-def-row') && depth(next) > own) {
                        const after = next.nextElementSibling;
                        next.remove();
                        next = after;
                    }
                    row.remove();
                    dialog.close();
                })
                .catch((err) => showError(err.message));
        });
    }
});
