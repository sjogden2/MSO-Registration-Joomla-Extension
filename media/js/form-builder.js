/**
 * Admin Form Builder — drag-and-drop reordering for fields and form definitions. The order is part of the editor's
 * form (a jform[field_order][] / jform[form_order][] input per row), so a drag makes the editor dirty and Save
 * stores it (N25); deletes are saved at once.
 */
document.addEventListener('DOMContentLoaded', () => {

    const scriptOptions = Joomla.getOptions('com_regforms') || {};
    const baseUrl = scriptOptions.baseUrl || 'index.php?option=com_regforms';

    /**
     * Generic drag-and-drop reorder for a list container: the rows move in the page; the editor's Save stores the order.
     * @param {HTMLElement} container - The list element
     * @param {string} rowSelector - CSS selector for draggable rows
     */
    function initDragDrop(container, rowSelector) {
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

        container.addEventListener('drop', (e) => e.preventDefault());

        container.querySelectorAll(rowSelector).forEach(row => {
            row.draggable = true;
        });
    }

    // --- Form Fields drag-and-drop (on form definition edit page) ---
    const fieldsList = document.getElementById('formFieldsList');
    if (fieldsList) {
        const token = fieldsList.dataset.token;
        initDragDrop(fieldsList, '.field-row');

        // Delete question: a preview first (formfields.deleteField with preview=1: the saved answers and the references that
        // break; a question others depend on is refused there), one dialog that states them, then the delete
        fieldsList.querySelectorAll('.field-delete-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const fieldId = btn.dataset.fieldId;
                const name = titleOf(btn);
                const send = (extra) => {
                    const formData = new URLSearchParams({ field_id: fieldId, [token]: 1, ...extra });
                    return fetch(baseUrl + '&task=formfields.deleteField&format=json', { method: 'POST', body: formData })
                        .then(r => RegForms.parseJsonResponse(r));
                };
                request(send({ preview: 1 }), 'COM_REGFORMS_NOT_DELETED_TITLE', name)
                    .then((data) => {
                        if (!data) return null;
                        const n = data.answerCount || 0;
                        const refs = data.references || [];
                        const content = document.createDocumentFragment();
                        const para = (text) => { const p = document.createElement('p'); p.textContent = text; content.append(p); };
                        para(t(n === 0 ? 'COM_REGFORMS_DELETE_QUESTION_ANSWERS_0' : (n === 1 ? 'COM_REGFORMS_DELETE_QUESTION_ANSWERS_1' : 'COM_REGFORMS_DELETE_QUESTION_ANSWERS'), n));
                        if (refs.length) {
                            para(t('COM_REGFORMS_DELETE_QUESTION_REFERENCES'));
                            const ul = document.createElement('ul');
                            refs.forEach((r) => { const li = document.createElement('li'); li.textContent = r.where + ': ' + r.what; ul.append(li); });
                            content.append(ul);
                        }
                        return RegForms.AdminDialog.confirm({
                            id: 'deleteQuestionDialog', title: t('COM_REGFORMS_DELETE_QUESTION_TITLE', name), content,
                            after: t('COM_REGFORMS_DELETE_AT_ONCE'), ok: t('COM_REGFORMS_DELETE_QUESTION_OK'), danger: true,
                        });
                    })
                    .then((go) => go ? request(send({ confirm_data_loss: 1 }), 'COM_REGFORMS_NOT_DELETED_TITLE', name) : null)
                    .then((data) => {
                        if (!data) return;
                        btn.closest('.field-row').remove();
                        RegForms.DirtyForm.forget('jform[field_order][]', fieldId);   // deleted already: not an unsaved change
                    });
            });
        });
    }

    /** The name in a row (its title), for the dialogs. */
    function titleOf(btn) {
        return (btn.closest('.rf-item-row')?.querySelector('.rf-item-title')?.textContent || '').trim();
    }

    /**
     * A JSON request's data, or null after a message: a refusal shows the server's message (it says what to do); a
     * failure to reach the server or read its answer adds "Reload the page and try again".
     */
    function request(promise, titleKey, name) {
        return promise
            .then((json) => {
                if (json.success) return json.data || {};
                RegForms.AdminDialog.alert({ title: t(titleKey, name), text: json.message });
                return null;
            }, (err) => {
                RegForms.AdminDialog.alert({ title: t(titleKey, name), text: err.message, after: t('COM_REGFORMS_ERR_RELOAD') });
                return null;
            });
    }

    // --- Email Template delete buttons (on form definition edit page) ---
    document.querySelectorAll('.email-template-delete-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const templateId = btn.dataset.templateId;
            const name = titleOf(btn);
            const token = document.querySelector('#formFieldsList')?.dataset.token || '';
            RegForms.AdminDialog.confirm({
                id: 'deleteTemplateDialog', title: t('COM_REGFORMS_DELETE_TEMPLATE_TITLE', name), text: t('COM_REGFORMS_DELETE_TEMPLATE_TEXT'),
                after: t('COM_REGFORMS_DELETE_AT_ONCE'), ok: t('COM_REGFORMS_DELETE_TEMPLATE_OK'), danger: true,
            }).then((go) => {
                if (!go) return null;
                const formData = new URLSearchParams({ template_id: templateId });
                if (token) formData.append(token, 1);
                return request(fetch(baseUrl + '&task=emailtemplate.deleteTemplate&format=json', { method: 'POST', body: formData })
                    .then(r => RegForms.parseJsonResponse(r)), 'COM_REGFORMS_NOT_DELETED_TITLE', name);
            }).then((data) => {
                if (data) btn.closest('.email-template-row').remove();
            });
        });
    });

    // --- Email template duplicate ---
    document.querySelectorAll('.email-template-duplicate-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const templateId = btn.dataset.templateId;
            const token = document.querySelector('#formFieldsList')?.dataset.token || '';
            const formData = new URLSearchParams({ template_id: templateId });
            if (token) formData.append(token, 1);
            request(fetch(baseUrl + '&task=emailtemplate.duplicateTemplate&format=json', { method: 'POST', body: formData })
                .then(r => RegForms.parseJsonResponse(r)), 'COM_REGFORMS_NOT_DUPLICATED_TITLE', titleOf(btn))
                .then((data) => {
                    // Edit the new copy
                    if (data) window.location.href = baseUrl + '&task=emailtemplate.edit&id=' + data.newId;
                });
        });
    });

    // --- Form Definitions drag-and-drop (on tournament edit page) ---
    const formDefsList = document.getElementById('formDefinitionsList');
    if (formDefsList) {
        const token = formDefsList.dataset.token;
        initDragDrop(formDefsList, '.form-def-row');
        initDeleteForm(formDefsList, token);
        initSetupCheck(token);
    }

    /** A language string (Text::script in the view) with its %s / %d / %1$s arguments filled in. */
    function t(key, ...args) {
        let i = 0;
        return Joomla.Text._(key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++]));
    }
    /** KEY_1 for one, KEY otherwise (the language file's plural forms), with the count filled in. */
    function plural(key, n) {
        return t(n === 1 ? key + '_1' : key, n);
    }

    /**
     * Setup check (N51): Ignore / Stop ignoring saves at once (tournaments.setupIgnore) and moves the warning between
     * the shown list and the ignored list.
     */
    function initSetupCheck(token) {
        const box = document.getElementById('setupCheck');
        if (!box) return;
        const shown = document.getElementById('setupCheckShown');
        const ignored = document.querySelector('#setupCheckIgnored ul');
        const refresh = () => {
            const s = shown.children.length;
            const i = ignored.children.length;
            document.getElementById('setupCheckCount').textContent = plural('COM_REGFORMS_SETUP_THINGS', s);
            document.getElementById('setupCheckTitle').classList.toggle('regforms-hidden', !s);
            document.getElementById('setupCheckIgnoredCount').textContent = plural('COM_REGFORMS_SETUP_IGNORED', i);
            document.getElementById('setupCheckIgnored').classList.toggle('regforms-hidden', !i);
            box.classList.toggle('regforms-hidden', !s && !i);
        };
        box.addEventListener('click', (e) => {
            const btn = e.target.closest('.rf-setup-toggle');
            if (!btn) return;
            const li = btn.closest('li');
            const ignore = li.parentElement === shown;
            btn.disabled = true;
            const body = new URLSearchParams();
            body.append('tournament_id', box.dataset.tournamentId);
            body.append('key', li.dataset.key);
            body.append('ignore', ignore ? '1' : '0');
            body.append(token, 1);
            fetch(baseUrl + '&task=tournaments.setupIgnore&format=json', { method: 'POST', body })
                .then((r) => RegForms.parseJsonResponse(r))
                .then((json) => {
                    if (!json.success) throw new Error(json.message);
                    (ignore ? ignored : shown).append(li);
                    btn.textContent = t(ignore ? 'COM_REGFORMS_SETUP_STOP_IGNORING' : 'COM_REGFORMS_SETUP_IGNORE');
                    refresh();
                })
                .catch((err) => RegForms.AdminDialog.alert({ title: t('COM_REGFORMS_SETUP_NOT_CHANGED'), text: err.message, after: t('COM_REGFORMS_ERR_RELOAD') }))
                .finally(() => { btn.disabled = false; });
        });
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
            body.replaceChildren(el('p', t('COM_REGFORMS_DELETE_FORM_LOADING'), 'text-muted mb-0'));
            dialog.showModal();

            fetch(baseUrl + '&task=formdefinitions.deleteFormPreview&format=json&form_id=' + encodeURIComponent(formId) + '&' + token + '=1')
                .then((r) => RegForms.parseJsonResponse(r))
                .then((json) => {
                    if (!json.success) throw new Error(json.message);
                    const d = json.data;
                    const c = d.counts;
                    const nodes = [];
                    // The sentence from the language file, with the form's name in bold
                    const intro = el('p');
                    const sentence = c.forms > 1 ? t('COM_REGFORMS_DELETE_FORM_INTRO_BENEATH', '\u0000', plural('COM_REGFORMS_DELETE_FORM_FORMS', c.forms - 1))
                        : t('COM_REGFORMS_DELETE_FORM_INTRO', '\u0000');
                    const [before, after] = sentence.split('\u0000');
                    intro.append(before, el('strong', d.title), after);
                    nodes.push(intro);
                    const what = el('ul');
                    if (c.forms > 1) {
                        what.append(el('li', d.forms.map((f) => f.title).join(', ')));
                    }
                    what.append(el('li', plural('COM_REGFORMS_DELETE_FORM_QUESTIONS', c.fields) + ', ' + plural('COM_REGFORMS_DELETE_FORM_TEMPLATES', c.templates)));
                    const entries = el('li');
                    const withAnswers = c.testSubmissions
                        ? t('COM_REGFORMS_DELETE_FORM_WITH_ANSWERS_TEST', '\u0000', plural('COM_REGFORMS_DELETE_FORM_TEST_ENTRIES', c.testSubmissions))
                        : t('COM_REGFORMS_DELETE_FORM_WITH_ANSWERS', '\u0000');
                    const [pre, post] = withAnswers.split('\u0000');
                    entries.append(pre, el('strong', plural('COM_REGFORMS_DELETE_FORM_ENTRIES', c.submissions)), post);
                    what.append(entries);
                    nodes.push(what);
                    // Show rules (#6) of questions that stay depend on its questions: refused, nothing to confirm
                    if (d.refusals && d.refusals.length) {
                        nodes.push(el('p', t('COM_REGFORMS_DELETE_FORM_REFUSED'), 'mb-1'));
                        const ul = el('ul', undefined, 'delete-form-refusals mb-0');
                        d.refusals.forEach((r) => ul.append(el('li', r)));
                        nodes.push(ul);
                        body.replaceChildren(...nodes);
                        return;
                    }
                    if (d.references.length) {
                        nodes.push(el('p', t('COM_REGFORMS_DELETE_FORM_REFERENCES'), 'mb-1'));
                        const refs = el('ul', undefined, 'delete-form-references');
                        d.references.forEach((r) => {
                            const li = el('li');
                            // placeholders and recipients are code; schedule refs are words
                            li.append(r.where + ': ', /\[\[|^recipient /.test(r.what) ? el('code', r.what) : r.what);
                            refs.append(li);
                        });
                        nodes.push(refs);
                    } else {
                        nodes.push(el('p', t('COM_REGFORMS_DELETE_FORM_NO_REFERENCES'), 'text-muted'));
                    }
                    nodes.push(el('p', t('COM_REGFORMS_DELETE_FORM_UNDO'), 'mb-0'));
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
                    const gone = [row];
                    while (next && next.matches('.form-def-row') && depth(next) > own) {
                        gone.push(next);
                        next = next.nextElementSibling;
                    }
                    gone.forEach((r) => {
                        r.remove();
                        RegForms.DirtyForm.forget('jform[form_order][]', r.dataset.formDefId);   // deleted already: not an unsaved change
                    });
                    dialog.close();
                })
                .catch((err) => showError(err.message));
        });
    }
});
