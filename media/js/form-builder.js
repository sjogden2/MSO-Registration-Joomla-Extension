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
                if (!json.success) console.error('Reorder failed:', json.message);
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
                        if (!confirm('This field has ' + n + ' saved answer(s) in existing submissions.\n\nDeleting the field PERMANENTLY DELETES those answers. Continue?')) {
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
    }
});
