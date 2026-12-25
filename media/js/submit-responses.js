/**
 * Submit Responses — collects form data from server-rendered DOM elements.
 * Each .question element has data-field-id and data-field-type attributes
 * that drive value extraction without needing the original question definitions.
 */
window.RegForms = window.RegForms || {};

RegForms.Responses = (function () {
    const { validateField } = RegForms.Validation;

    function extractAnswer(qEl, fieldType, fieldId) {
        const label = qEl.querySelector('.questionTitle')?.textContent || '';
        const required = qEl.hasAttribute('data-required');

        switch (fieldType) {
            case 'TEXT':
            case 'NUMBER':
            case 'EMAIL':
            case 'PHONE':
            case 'PARAGRAPH_TEXT':
            case 'DATE':
            case 'DATETIME':
            case 'TIME':
            case 'DURATION':
            case 'DROPDOWN':
            case 'MULTI_COLUMN':
            case 'LIST': {
                const input = qEl.querySelector('input, textarea, select');
                return {
                    question: label,
                    answer: input?.value || '',
                    required,
                    key: input?.name || '',
                    fieldId,
                    isEmailField: fieldType === 'EMAIL',
                    valid: validateField(input, qEl),
                    questionContainer: qEl,
                    element: input,
                };
            }
            case 'RANK': {
                const items = Array.from(qEl.querySelectorAll('.rankList .rankItem'));
                return {
                    question: label,
                    answer: items.map(el => el.dataset.value).join(' | '),
                    required,
                    key: '',
                    fieldId,
                    isEmailField: false,
                    valid: true,
                    questionContainer: qEl,
                    element: items[0] || null,
                };
            }
            case 'MULTIPLE_CHOICE':
            case 'CHECKBOX':
            case 'SCALE':
            case 'RATING': {
                const els = Array.from(qEl.querySelectorAll('input[type="radio"], input[type="checkbox"]'));
                return {
                    question: label,
                    answer: els.filter(e => e.checked).map(e => e.value).join(' | '),
                    required,
                    key: els[0]?.name || '',
                    fieldId,
                    isEmailField: false,
                    valid: validateField(els[0], qEl, fieldType === 'CHECKBOX' ? els : []),
                    questionContainer: qEl,
                    element: els[0],
                };
            }
            case 'GRID':
            case 'CHECKBOX_GRID': {
                // One answer per field: "Row: Column | Row: Column" (checkbox grid: "Row: A, B")
                const rows = Array.from(qEl.querySelectorAll('tr[data-row]'));
                const parts = [];
                rows.forEach(tr => {
                    const checked = Array.from(tr.querySelectorAll('input')).filter(e => e.checked).map(e => e.value);
                    if (checked.length) parts.push(tr.dataset.row + ': ' + checked.join(', '));
                });
                const firstInput = qEl.querySelector('input');
                return {
                    question: label,
                    answer: parts.join(' | '),
                    required,
                    key: firstInput?.name || '',
                    fieldId,
                    isEmailField: false,
                    valid: validateField(firstInput, qEl),
                    questionContainer: qEl,
                    element: firstInput,
                };
            }
            case 'SCHEDULE': {
                const input = qEl.querySelector('input[type="text"].schedule-value');
                return {
                    question: label,
                    answer: input?.value || '',
                    required,
                    key: input?.name || '',
                    fieldId,
                    isEmailField: false,
                    valid: validateField(input, qEl),
                    questionContainer: qEl,
                    element: input,
                };
            }
            default:
                return null;
        }
    }

    function collectResponses() {
        const sectionEls = [
            document.getElementById('primaryQuestions'),
            ...document.querySelectorAll('.sub-form-entry'),
        ];

        return sectionEls.map(section => {
            const formDefId = parseInt(section.dataset.formDefinitionId) || 0;
            const entityType = section.dataset.entityType || '';

            const fields = [];

            section.querySelectorAll('.question[data-field-id]').forEach(qEl => {
                // A question a show rule hides is not sent (#6); the server would drop its answer anyway
                if (qEl.hasAttribute('data-rule-hidden')) return;
                // Display only (#78) has no answer; the server refuses one
                if (qEl.hasAttribute('data-display-only')) return;
                const fieldId = parseInt(qEl.dataset.fieldId) || null;
                const fieldType = qEl.dataset.fieldType;
                if (!fieldType) return;
                const result = extractAnswer(qEl, fieldType, fieldId);
                if (result) {
                    if (Array.isArray(result)) {
                        fields.push(...result);
                    } else {
                        fields.push(result);
                    }
                }
            });

            const timestampEl = section.querySelector('.question[data-field-type="TIMESTAMP"]');
            if (timestampEl) {
                fields.push({
                    question: 'Timestamp',
                    answer: new Date().toLocaleString(),
                    required: true,
                    fieldId: null,
                    isEmailField: false,
                    valid: true,
                });
            }

            const uuid = section.querySelector('input[name="uuid"]')?.value || '';
            const parentUuid = section.querySelector('input[name="parent_uuid"]')?.value || null;

            return {
                formDefinitionId: formDefId,
                entityType,
                uuid,
                parentUuid: entityType !== 'team' ? parentUuid : null,
                fields,
            };
        });
    }

    let _submitBtn;

    function setLoading(loading = true, text = '') {
        if (!_submitBtn) _submitBtn = document.getElementById('submitBtn');
        if (_submitBtn) _submitBtn.disabled = loading;
        RegForms.Dialogs.loadingScreen.setLoading(loading, text);
    }

    return { extractAnswer, collectResponses, setLoading };
})();
