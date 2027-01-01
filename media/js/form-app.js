/**
 * Main form application — handles sub-form management, validation wiring,
 * and form submission. Primary form fields are server-rendered by PHP.
 * Sub-forms use <template> elements cloned on demand.
 */
(function () {
    const config = RegFormsConfig;
    const isEdit = config.isEdit;
    // Live, test (draft, managers) and manager (closed, managers) pages post; locked (closed) pages have no Submit button
    const isLive = ['live', 'test', 'manager'].includes(config.displayMode);

    const { validateField, validateFieldOnlyClear, scrollToFirstInvalid } = RegForms.Validation;
    const { constructDialog, constructSubmitDialog, openErrorDialog } = RegForms.Dialogs;
    const { collectResponses, setLoading } = RegForms.Responses;

    const form = document.getElementById('regForm');
    const submitBtn = document.getElementById('submitBtn');
    const {openDialog: openSubmitDialog} = constructSubmitDialog(() => submitFormData(form));

    // --- Validation wiring ---

    function wireValidationListeners(container) {
        container.querySelectorAll(
            'input[type="text"], input[type="email"], input[type="tel"], input[type="number"], input[type="date"], input[type="datetime-local"], input[type="time"], textarea, select'
        ).forEach(el => {
            const qContainer = el.closest('.question');
            el.addEventListener('input', () => validateFieldOnlyClear(el, qContainer));
            el.addEventListener('blur', () => validateField(el, qContainer));
        });

        container.querySelectorAll('input[type="radio"], input[type="checkbox"]').forEach(el => {
            const qContainer = el.closest('.question');
            const group = el.type === 'checkbox'
                ? Array.from(qContainer.querySelectorAll('input[name="' + el.name + '"]'))
                : [];
            el.addEventListener('change', () => validateField(el, qContainer, group));
        });
    }

    // --- Show rules (#6) ---
    // A question with data-show-when follows its source on the page: in its own section, else in the page's
    // main section (a sub-form entry's parent). data-rule-hidden marks a hidden question (set by the server
    // when the source is a stored entry above): not shown, not required, not sent. Hiding keeps what was typed.

    function answerOf(qEl) {
        if (!qEl || qEl.hasAttribute('data-rule-hidden')) return '';
        const checked = Array.from(qEl.querySelectorAll('input[type="radio"], input[type="checkbox"]')).filter(e => e.checked);
        if (checked.length || qEl.querySelector('input[type="radio"], input[type="checkbox"]')) {
            return checked.map(e => e.value).join(' | ');
        }
        return qEl.querySelector('select, input, textarea')?.value || '';
    }

    function setRuleHidden(qEl, hidden) {
        const changed = hidden !== qEl.hasAttribute('data-rule-hidden');
        qEl.classList.toggle('regforms-hidden', hidden);
        qEl.toggleAttribute('data-rule-hidden', hidden);
        // Disabled controls are left out of the browser's required checks; only the ones disabled here come back
        qEl.querySelectorAll('input, select, textarea').forEach(el => {
            if (hidden && !el.disabled) {
                el.disabled = true;
                el.dataset.ruleDisabled = '1';
            } else if (!hidden && el.dataset.ruleDisabled) {
                el.disabled = false;
                delete el.dataset.ruleDisabled;
            }
        });
        if (changed) {
            // e.g. a hidden schedule question's pick stops blocking the other schedule questions (schedule-timeline.js)
            document.dispatchEvent(new CustomEvent('regforms:ruleVisibility', { detail: { question: qEl, hidden } }));
        }
    }

    function applyShowRules() {
        const primary = document.getElementById('primaryQuestions');
        const sections = [primary, ...document.querySelectorAll('.sub-form-list .sub-form-entry')];
        sections.forEach(section => {
            if (!section) return;
            // In rule order: a source may come after its question (N26), and is decided before it
            const byId = {};
            const fields = [];
            section.querySelectorAll('.question[data-show-when]').forEach(qEl => {
                const raw = JSON.parse(qEl.dataset.showWhen);
                const rule = RegForms.ShowRules.rule({ showWhen: raw });
                if (!rule) return;
                if (rule.column && raw.table) rule.table = raw.table;   // a multi-column source: its key and the rule's column
                byId[qEl.dataset.fieldId] = qEl;
                fields.push([qEl.dataset.fieldId, rule]);
            });
            RegForms.ShowRules.evaluationOrder(fields).forEach(([id, rule]) => {
                const qEl = byId[id];
                if (!rule) {
                    setRuleHidden(qEl, false);   // a rule on a cycle: shown, like the server
                    return;
                }
                const sel = '.question[data-field-id="' + rule.fieldId + '"]';
                const source = section.querySelector(sel) || (section !== primary ? primary.querySelector(sel) : null);
                setRuleHidden(qEl, !RegForms.ShowRules.matches(rule, answerOf(source)));
            });
        });
    }

    form.addEventListener('change', applyShowRules);
    form.addEventListener('input', applyShowRules);

    // --- Block-event clashes (N8) ---
    // Two ticked events whose block times overlap for the team are refused (the server refuses them too). The team
    // number is typed on this page (config.teamFieldId), or stored above (config.blocks: that team's times only). As
    // on the server, an answer is checked only once it differs from the one the page opened with.

    function eventsOf(qEl) {
        return Array.from(qEl.querySelectorAll('input[type="checkbox"]')).filter(b => b.checked).map(b => b.value).sort();
    }

    function applyBlockClashes() {
        (config.blockClash || []).forEach(cfg => {
            const primary = document.getElementById('primaryQuestions');
            let blocks = cfg.blocks || [];
            let label = cfg.teamLabel || '';
            if (cfg.teamFieldId) {
                const team = (primary.querySelector('.question[data-field-id="' + cfg.teamFieldId + '"] input, .question[data-field-id="' + cfg.teamFieldId + '"] select')?.value || '').trim();
                blocks = RegForms.BlockClash.blocksFor(cfg.blockEvents, team);
                label = RegForms.t('COM_REGFORMS_TEAM_N', team);
            }
            const sel = '.question[data-field-id="' + cfg.eventsFieldId + '"]';
            document.querySelectorAll('#primaryQuestions ' + sel + ', .sub-form-list .sub-form-entry ' + sel).forEach(qEl => {
                const boxes = Array.from(qEl.querySelectorAll('input[type="checkbox"]'));
                if (!boxes.length) return;
                const events = eventsOf(qEl);
                const unchanged = qEl.dataset.initialEvents !== undefined && qEl.dataset.initialEvents === JSON.stringify(events);
                const clashes = qEl.hasAttribute('data-rule-hidden') || unchanged ? [] : RegForms.BlockClash.find(blocks, events);
                const message = clashes.length ? RegForms.BlockClash.message(clashes, label) : '';
                if (message !== (qEl.dataset.customError || '')) {
                    if (message) qEl.dataset.customError = message;
                    else delete qEl.dataset.customError;
                    validateField(boxes[0], qEl, boxes);   // sets the checkboxes' validity and the message under the question
                }
            });
        });
    }

    // Stored entries' answers as the page opened (a stored clash is not re-checked until the events change)
    if ((config.blockClash || []).length) {
        config.blockClash.forEach(cfg => document.querySelectorAll('.question[data-field-id="' + cfg.eventsFieldId + '"]').forEach(qEl => {
            if (config.isEdit || qEl.closest('.sub-form-list .sub-form-entry[id]')) qEl.dataset.initialEvents = JSON.stringify(eventsOf(qEl));
        }));
        form.addEventListener('change', applyBlockClashes);
        form.addEventListener('input', applyBlockClashes);
    }

    // --- Sub-form state ---

    const subFormState = {};

    config.subForms.forEach(sf => {
        const listEl = document.getElementById('subFormList_' + sf.id);
        const existing = listEl.querySelectorAll('.sub-form-entry');

        subFormState[sf.id] = {
            count: existing.length,
            maxInstances: sf.maxInstances,
            title: sf.title,
            listEl: listEl,
            addBtn: document.getElementById('addSubFormBtn_' + sf.id),
        };

        existing.forEach(entry => {
            wireValidationListeners(entry);
            const removeBtn = entry.querySelector('.deleteStudentButton');
            if (removeBtn) {
                removeBtn.addEventListener('click', () => removeSubFormEntry(sf.id, entry));
            }
        });
    });

    // --- Sub-form management ---

    function addSubFormEntry(sfId) {
        const st = subFormState[sfId];
        if (st.count >= st.maxInstances) return;
        st.count++;

        const prefix = 'sf' + sfId + '_' + st.count;
        const template = document.getElementById('subFormTemplate_' + sfId);
        const clone = template.content.cloneNode(true);
        const entry = clone.querySelector('.sub-form-entry');
        entry.id = prefix;

        entry.dataset.formDefinitionId = template.dataset.formDefinitionId;
        entry.dataset.entityType = template.dataset.entityType;

        entry.innerHTML = entry.innerHTML.replaceAll('__PREFIX__', prefix);
        const titleEl = entry.querySelector('.subFormTitle');
        if (titleEl) titleEl.textContent = st.title + ' ' + st.count;

        const uuidInput = entry.querySelector('input[name="uuid"]');
        if (uuidInput && !uuidInput.value) uuidInput.value = crypto.randomUUID();

        // Sub-form entries always belong to the submission being created on this page (the primary
        // section) — on a ?linked_to= page, config.fkValue is the primary section's own parent.
        const fkInput = entry.querySelector('input[name="parent_uuid"]');
        if (fkInput && !fkInput.value) {
            fkInput.value = document.querySelector('#primaryQuestions input[name="uuid"]')?.value || '';
        }

        wireValidationListeners(entry);
        entry.querySelector('.deleteStudentButton')
            .addEventListener('click', () => removeSubFormEntry(sfId, entry));

        st.listEl.appendChild(entry);
        applyShowRules();
        updateSubFormButtons();
    }

    function removeSubFormEntry(sfId, entryDiv) {
        entryDiv.remove();
        const st = subFormState[sfId];
        st.count--;

        Array.from(st.listEl.children).forEach((div, i) => {
            const title = div.querySelector('.subFormTitle');
            if (title) title.textContent = st.title + ' ' + (i + 1);
        });
        updateSubFormButtons();
    }

    function updateSubFormButtons() {
        let hasSubForms = config.subForms.length === 0;
        for (const sfId in subFormState) {
            const st = subFormState[sfId];
            if (st.count > 0) hasSubForms = true;
            if (st.count < st.maxInstances) {
                st.addBtn.disabled = false;
                st.addBtn.textContent = RegForms.t('COM_REGFORMS_FORM_ADD', st.title);
            } else {
                st.addBtn.disabled = true;
                st.addBtn.textContent = RegForms.t('COM_REGFORMS_FORM_ADD_MAX', st.title);
            }
        }
        if (submitBtn) submitBtn.disabled = !hasSubForms;
    }

    function getDialogText() {
        if (isEdit) return RegForms.t('COM_REGFORMS_FORM_CONFIRM_SAVE');
        const parts = [];
        for (const sfId in subFormState) {
            const st = subFormState[sfId];
            if (st.count > 0) parts.push(st.count + ' ' + st.title);
        }
        if (parts.length) return RegForms.t('COM_REGFORMS_FORM_CONFIRM_SUBMIT_WITH', parts.join(', '));
        return RegForms.t('COM_REGFORMS_FORM_CONFIRM_SUBMIT');
    }

    // --- Wire up buttons ---

    config.subForms.forEach(sf => {
        const btn = document.getElementById('addSubFormBtn_' + sf.id);
        if (btn) btn.addEventListener('click', () => addSubFormEntry(sf.id));
    });

    // --- Submission ---

    window.validateSubmission = function (e) {
        if (e?.preventDefault) e.preventDefault();
        if (!isLive) return;
        setLoading(true, RegForms.t('COM_REGFORMS_FORM_VALIDATING'));
        const responses = collectResponses();
        if (!form.checkValidity()) {
            setLoading(false);
            scrollToFirstInvalid(responses);
            return;
        }
        setLoading(false);
        // Schedule conflicts the events allow (U10) and pair-rule breaks (Phase 13a): listed, and submitted only with
        // "Submit anyway" (one dialog when both apply)
        const conflicts = RegForms.ScheduleConflicts ? RegForms.ScheduleConflicts.list() : [];
        const pairBreaks = RegForms.SchedulePairBreaks ? RegForms.SchedulePairBreaks.list() : [];
        if (!conflicts.length && !pairBreaks.length) {
            openSubmitDialog(getDialogText());
            return;
        }
        const content = document.createElement('div');
        const section = (introText, items, cls) => {
            const intro = document.createElement('p');
            intro.textContent = introText;
            const list = document.createElement('ul');
            list.className = cls;
            items.forEach(c => {
                const li = document.createElement('li');
                li.textContent = c.text;
                list.append(li);
            });
            content.append(intro, list);
        };
        if (conflicts.length) {
            section(RegForms.t('COM_REGFORMS_FORM_CONFLICTS_INTRO'), conflicts, 'schedule-conflict-list');
        }
        if (pairBreaks.length) {
            section(RegForms.t('COM_REGFORMS_FORM_PAIR_BREAKS_INTRO'), pairBreaks, 'schedule-pair-break-list');
        }
        const outro = document.createElement('p');
        outro.textContent = getDialogText();
        content.append(outro);
        const title = RegForms.t(conflicts.length && pairBreaks.length ? 'COM_REGFORMS_FORM_SUBMIT_BOTH'
            : conflicts.length ? 'COM_REGFORMS_FORM_SUBMIT_CONFLICTS' : 'COM_REGFORMS_FORM_SUBMIT_PAIR_BREAK');
        openSubmitDialog(content, null, { title: title, submitLabel: RegForms.t('COM_REGFORMS_FORM_SUBMIT_ANYWAY'), closeLabel: RegForms.t('COM_REGFORMS_FORM_GO_BACK') });
    };

    async function submitFormData(form) {
        if (!isLive) return;
        try {
            setLoading(true, RegForms.t('COM_REGFORMS_FORM_VALIDATING'));
            const responses = collectResponses();
            if (!form.checkValidity()) {
                setLoading(false);
                scrollToFirstInvalid(responses);
                return;
            }

            setLoading(true, RegForms.t(isEdit ? 'COM_REGFORMS_FORM_SAVING' : 'COM_REGFORMS_FORM_SUBMITTING'));

            const payload = {
                tournament_id: config.tournamentId,
                sections: responses.map(resp => ({
                    form_definition_id: resp.formDefinitionId,
                    uuid: resp.uuid,
                    parent_uuid: resp.parentUuid || null,
                    fields: resp.fields.map(f => ({
                        fieldId: f.fieldId,
                        question: f.question,
                        answer: f.answer,
                        isEmailField: f.isEmailField || false,
                    })),
                })),
            };

            // The conflicts the dialog listed, confirmed with "Submit anyway" (the server refuses any it was not told about)
            if (RegForms.ScheduleConflicts) {
                payload.accepted_conflicts = RegForms.ScheduleConflicts.list().flatMap(c => c.keys);
            }
            if (RegForms.SchedulePairBreaks) {
                payload.accepted_pair_breaks = RegForms.SchedulePairBreaks.list().flatMap(c => c.keys);
            }

            const task = isEdit ? 'form.update' : 'form.submit';
            if (isEdit) payload.submission_uuid = config.submissionUuid;
            if (config.hasCaptcha) payload.captcha = getCaptchaResponse();

            const resp = await fetch(config.ajaxUrl + '&task=' + task, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    // Manager writes (draft test mode, closed): must carry the session token
                    ...(config.csrfToken ? { 'X-CSRF-Token': config.csrfToken } : {}),
                },
                body: JSON.stringify(payload),
            });

            const json = await RegForms.parseJsonResponse(resp);

            if (json.success && json.data?.status === 'OK') {
                setLoading(false);
                const warnings = json.data.warnings || [];

                if (config.returnTo) {
                    const returnUrl = new URL(window.location.href);
                    returnUrl.searchParams.delete('edit_form');
                    returnUrl.searchParams.delete('linked_to');
                    returnUrl.searchParams.delete('form');
                    returnUrl.searchParams.delete('return_to');
                    returnUrl.searchParams.set('edit', config.returnTo);
                    showWarnings(warnings, () => { window.location.href = returnUrl.toString(); });
                    return;
                }

                // Go to the summary of the entry just saved: the parent's when we came from
                // there (above), otherwise the entry's own — the new division registration, or a
                // linked form's own summary.
                const ownUuid = isEdit ? config.submissionUuid : responses[0].uuid;
                const summaryUrl = new URL(window.location.href);
                summaryUrl.searchParams.delete('edit_form');
                summaryUrl.searchParams.delete('linked_to');
                summaryUrl.searchParams.delete('form');
                summaryUrl.searchParams.delete('return_to');
                summaryUrl.searchParams.set('edit', ownUuid);
                showWarnings(warnings, () => {
                    setLoading(true, RegForms.t('COM_REGFORMS_FORM_OPENING_SUMMARY'));
                    window.location.href = summaryUrl.toString();
                });
            } else {
                resetCaptcha();
                throw new Error(json.message || RegForms.t('COM_REGFORMS_FORM_FAILED'));
            }
        } catch (err) {
            console.error(err);
            setLoading(false);
            openErrorDialog(RegForms.t('COM_REGFORMS_FORM_FAILED_BECAUSE', err.message), err.stack || JSON.stringify(err));
        }
    }

    // --- Email warnings (submission saved, but an email could not be sent) ---

    function showWarnings(warnings, onClose) {
        if (!warnings.length) {
            if (onClose) onClose();
            return;
        }
        const { dialog, header, body, actions } = constructDialog();
        const title = document.createElement('h2');
        title.textContent = RegForms.t('COM_REGFORMS_FORM_EMAIL_WARNING_TITLE');
        header.append(title);
        warnings.forEach(w => {
            const p = document.createElement('p');
            p.textContent = w;
            body.append(p);
        });
        const closeBtn = document.createElement('button');
        closeBtn.textContent = RegForms.t('COM_REGFORMS_OK');
        closeBtn.onclick = () => dialog.close();
        dialog.addEventListener('close', () => { if (onClose) onClose(); });
        actions.append(closeBtn);
        dialog.showModal();
    }

    // --- Captcha (rendered by the Joomla captcha plugin configured for the component) ---

    function getCaptchaResponse() {
        const container = document.getElementById('regformsCaptchaContainer');
        const input = container?.querySelector('textarea[name], input[name]:not([type="button"])');
        return input?.value || '';
    }

    function resetCaptcha() {
        if (config.hasCaptcha && window.grecaptcha?.reset) {
            try { window.grecaptcha.reset(); } catch (e) { /* widget not rendered */ }
        }
    }

    // --- Cancel / Back button (Back on pages that cannot be saved) ---

    const cancelBtn = document.getElementById('cancelBtn') || document.getElementById('backBtn');
    if (cancelBtn) {
        cancelBtn.addEventListener('click', () => {
            if (config.returnTo) {
                const returnUrl = new URL(window.location.href);
                returnUrl.searchParams.delete('edit_form');
                returnUrl.searchParams.delete('linked_to');
                returnUrl.searchParams.delete('form');
                returnUrl.searchParams.delete('return_to');
                returnUrl.searchParams.set('edit', config.returnTo);
                window.location.href = returnUrl.toString();
            } else {
                window.history.back();
            }
        });
    }

    // Back from the summary (bfcache) must not show the page frozen in its "Saved" overlay
    window.addEventListener('pageshow', (e) => { if (e.persisted) setLoading(false); });

    // --- Initialize ---

    wireValidationListeners(document.getElementById('primaryQuestions'));
    document.querySelectorAll('.question[data-rule-hidden]').forEach(qEl => setRuleHidden(qEl, true));
    applyShowRules();

    if (config.fkValue) {
        const fkInput = document.querySelector('#primaryQuestions input[name="parent_uuid"]');
        if (fkInput && !fkInput.value) fkInput.value = config.fkValue;
    }

    updateSubFormButtons();
})();
