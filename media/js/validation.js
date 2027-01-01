/**
 * Validation — field validation utilities for registration forms.
 */
window.RegForms = window.RegForms || {};

RegForms.Validation = (function () {
    function markInvalid(element, message = RegForms.t('COM_REGFORMS_VALID_REQUIRED')) {
        element.classList.add('invalid');
        element.setAttribute('aria-invalid', 'true');
        const errorText = element.querySelector('.questionError');
        if (errorText) {
            errorText.textContent = message;
        }
    }

    function clearInvalid(questionEl) {
        questionEl.classList.remove('invalid');
        questionEl.removeAttribute('aria-invalid');
    }

    function validateField(field, questionContainer, checkboxGroup = []) {
        if (!field || !questionContainer) return true;

        if (checkboxGroup?.length > 0) {
            const isRequired = questionContainer.querySelector('.questionTitle.required') !== null;
            // data-custom-error: a page check the browser does not know (block-event clashes, N8)
            const message = (isRequired && checkboxGroup.filter(el => el.checked).length === 0)
                ? RegForms.t('COM_REGFORMS_VALID_PICK_ONE')
                : (questionContainer.dataset.customError || '');
            checkboxGroup.forEach(el => el.setCustomValidity(message));
        }
        if (!field.checkValidity()) {
            markInvalid(questionContainer, field.validationMessage);
            return false;
        } else {
            clearInvalid(questionContainer);
            return true;
        }
    }

    function validateFieldOnlyClear(field, questionContainer) {
        if (field.checkValidity()) {
            clearInvalid(questionContainer);
        }
    }

    function scrollToFirstInvalid(responses) {
        for (let i = 0; i < responses.length; i++) {
            const fields = responses[i].fields;
            if (!Array.isArray(fields)) continue;
            const invalid = fields.find(q => !q.valid);
            if (invalid?.questionContainer && invalid?.element) {
                invalid.questionContainer.scrollIntoView({ behavior: 'smooth' });
                invalid.element.focus({ preventScroll: true });
                return;
            }
        }
    }

    return { markInvalid, clearInvalid, validateField, validateFieldOnlyClear, scrollToFirstInvalid };
})();
