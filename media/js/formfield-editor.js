/**
 * Question editor (admin formfield edit page): type-specific sections, the options list with capacity
 * limits, paste from spreadsheet, schedule timeslots, Prefill and Conditional, and serialising them into jform[options]
 * and jform[field_config] before submit. Data from PHP: Joomla.getOptions('com_regforms.formfield'); every string from
 * the language file (Text::script in the view).
 */
document.addEventListener('DOMContentLoaded', function() {
    /** A language string with %s / %d / %1$s filled in. */
    function t(key, ...args) {
        let i = 0;
        return Joomla.Text._(key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++]));
    }
    /** KEY_1 for one, KEY otherwise; the count filled in. */
    function plural(key, n) {
        return t(n === 1 ? key + '_1' : key, n);
    }

    const fieldTypeSelect = document.getElementById('jform_field_type');
    const optionsSection = document.getElementById('optionsSection');
    const numberSection = document.getElementById('numberSection');
    const gridSection = document.getElementById('gridSection');
    const scaleSection = document.getElementById('scaleSection');
    const mediaSection = document.getElementById('mediaSection');
    const scheduleSection = document.getElementById('scheduleSection');
    const optionsList = document.getElementById('optionsList');
    const optionsTextarea = document.getElementById('jform_options');
    const configTextarea = document.getElementById('jform_field_config');

    // P22: Required does not apply to a type with nothing to answer
    const NO_ANSWER = (Joomla.getOptions('com_regforms.formfield') || {}).noAnswerTypes || [];
    const noAnswer = () => NO_ANSWER.includes(fieldTypeSelect.value);

    // Existing option limits (Formfield HtmlView)
    const existingOptionLimits = (Joomla.getOptions('com_regforms.formfield') || {}).optionLimits || {};

    // SCHEDULE "Full Event Name": a choice of the form's Student Events Field (N9; null = none set)
    const scheduleEvents = (Joomla.getOptions('com_regforms.formfield') || {}).scheduleEvents || null;
    const schedEventSelect = document.getElementById('schedEventFullName');
    if (schedEventSelect) {
        RegForms.EventNames.fill(schedEventSelect, scheduleEvents, schedEventSelect.dataset.value);
        schedEventSelect.addEventListener('change', function() { RegForms.EventNames.flag(schedEventSelect); });
        RegForms.DirtyForm.addCheck(function() {
            if (fieldTypeSelect.value !== 'SCHEDULE') return [];
            const p = RegForms.EventNames.problem(schedEventSelect.value, scheduleEvents, t('COM_REGFORMS_Q_SCHED_FULL_NAME'))
                || RegForms.EventNames.passingProblem(document.getElementById('schedEventPassing').value, t('COM_REGFORMS_Q_SCHED_PASSING'));
            return p ? [p] : [];
        });
    }

    // --- Conditional (#6; was Show only when): source question, condition, choice; stored in field_config.showWhen ---
    // A stored rule that no longer fits (its question or choice is gone) stays selected, flagged, and blocks Save.
    const showRule = (Joomla.getOptions('com_regforms.formfield') || {}).showRule || { rule: null, sources: [], ops: {} };
    const ruleSource = document.getElementById('showRuleSource');
    const ruleOp = document.getElementById('showRuleOp');
    const ruleValue = document.getElementById('showRuleValue');
    // A multi-column question (13b step 5): the rule tests one of its columns; the Choice list is that column's values
    const ruleColumn = document.getElementById('showRuleColumn');
    const columnOf = (source) => (source && source.columns ? source.columns.find((c) => String(c.id) === ruleColumn.value) || null : null);
    const valuesOf = (source) => (!source ? [] : source.columns ? (columnOf(source) || { values: [] }).values : source.options);
    const sourceById = (id) => showRule.sources.find((s) => String(s.id) === String(id)) || null;
    const flagged = (text) => {
        const opt = document.createElement('option');
        opt.textContent = '⚠ ' + text;
        opt.dataset.missing = '1';
        return opt;
    };
    const flagSelect = (select, chipText, title) => {
        const opt = select.options[select.selectedIndex];
        const missing = !!(opt && opt.dataset.missing);
        const wrap = select.closest('.rf-event-select') || select.parentNode;
        let chip = wrap.querySelector('.rf-rule-missing');
        select.classList.toggle('is-invalid', missing);
        if (missing && !chip) {
            chip = document.createElement('span');
            chip.className = 'badge rf-chip rf-error mt-1 rf-rule-missing';
            chip.textContent = chipText;
            chip.title = title;
            wrap.appendChild(chip);
        } else if (!missing && chip) {
            chip.remove();
        }
    };

    function fillRuleOps(source, current) {
        ruleOp.textContent = '';
        (source ? source.ops : []).forEach((op) => {
            const opt = document.createElement('option');
            opt.value = op;
            opt.textContent = showRule.ops[op] || op;
            ruleOp.appendChild(opt);
        });
        if (!source) {
            // P20: nothing to choose until a question is chosen, and the select says so
            const opt = document.createElement('option');
            opt.value = '';
            opt.textContent = t('COM_REGFORMS_Q_COND_CHOOSE_FIRST');
            ruleOp.appendChild(opt);
        }
        if (current && source && !source.ops.includes(current)) {
            const opt = flagged(t('COM_REGFORMS_Q_COND_OP_MISFIT', showRule.ops[current] || current));
            opt.value = current;
            ruleOp.insertBefore(opt, ruleOp.firstChild);
        }
        if (current) ruleOp.value = current;
        ruleOp.disabled = !source;
    }

    // "matches exactly" / "does not match exactly" take a set of choices: the Choice list becomes a multi-select
    const SET_OPS = ['matches', 'not_matches'];
    const isSetOp = () => SET_OPS.includes(ruleOp.value);

    function fillRuleColumns(source, current) {
        const multi = !!(source && source.columns);
        document.getElementById('showRuleColumnWrap').classList.toggle('regforms-hidden', !multi);
        ruleColumn.textContent = '';
        if (!multi) return;
        const blank = document.createElement('option');
        blank.value = '';
        blank.textContent = t('COM_REGFORMS_Q_COND_SELECT_COLUMN');
        ruleColumn.appendChild(blank);
        source.columns.forEach((c) => {
            const opt = document.createElement('option');
            opt.value = c.id;
            opt.textContent = c.label;
            ruleColumn.appendChild(opt);
        });
        if (current && !source.columns.some((c) => String(c.id) === String(current))) {
            const opt = flagged(t('COM_REGFORMS_Q_COND_COLUMN_GONE'));
            opt.value = current;
            ruleColumn.insertBefore(opt, blank.nextSibling);
        }
        ruleColumn.value = current ? String(current) : '';
        flagSelect(ruleColumn, t('COM_REGFORMS_Q_NOT_AVAILABLE'), t('COM_REGFORMS_Q_COND_COLUMN_GONE_TITLE'));
    }

    function fillRuleValues(source, current) {
        const multi = isSetOp();
        const chosen = (Array.isArray(current) ? current : (current ? [current] : [])).map(String);
        ruleValue.textContent = '';
        ruleValue.multiple = multi;
        ruleValue.size = multi ? Math.min(Math.max(valuesOf(source).length + chosen.length, 2), 6) : 0;
        if (!multi) {
            const blank = document.createElement('option');
            blank.value = '';
            blank.textContent = t(source ? 'COM_REGFORMS_Q_COND_SELECT_CHOICE' : 'COM_REGFORMS_Q_COND_CHOOSE_FIRST');
            ruleValue.appendChild(blank);
        }
        valuesOf(source).forEach((o) => {
            const opt = document.createElement('option');
            opt.value = o;
            opt.textContent = o;
            opt.selected = chosen.includes(o);
            ruleValue.appendChild(opt);
        });
        chosen.filter((c) => !valuesOf(source).includes(c)).forEach((c) => {
            const opt = flagged(t(source && source.columns ? 'COM_REGFORMS_Q_COND_NOT_IN_COLUMN' : 'COM_REGFORMS_Q_COND_NOT_A_CHOICE', c));
            opt.value = c;
            opt.selected = true;
            ruleValue.insertBefore(opt, ruleValue.firstChild && !multi ? ruleValue.firstChild.nextSibling : ruleValue.firstChild);
        });
        if (!multi) ruleValue.value = chosen[0] || '';
        ruleValue.disabled = !source;
        document.getElementById('showRuleValueHint')?.classList.toggle('regforms-hidden', !multi);
        flagRuleValues();
    }

    /** The "Not a choice" chip, when any chosen value is not a choice of the question. */
    function flagRuleValues() {
        const missing = Array.from(ruleValue.selectedOptions).some((o) => o.dataset.missing);
        const wrap = ruleValue.closest('.rf-event-select') || ruleValue.parentNode;
        let chip = wrap.querySelector('.rf-rule-missing');
        ruleValue.classList.toggle('is-invalid', missing);
        if (missing && !chip) {
            chip = document.createElement('span');
            chip.className = 'badge rf-chip rf-error mt-1 rf-rule-missing';
            chip.textContent = t('COM_REGFORMS_Q_NOT_A_CHOICE');
            chip.title = t('COM_REGFORMS_Q_NOT_A_CHOICE_TITLE');
            wrap.appendChild(chip);
        } else if (!missing && chip) {
            chip.remove();
        }
    }

    const ruleValues = () => Array.from(ruleValue.selectedOptions).map((o) => o.value).filter((v) => v !== '');

    function fillRuleSources() {
        const rule = showRule.rule || {};
        const stored = String(rule.fieldId || '');
        ruleSource.textContent = '';
        const none = document.createElement('option');
        none.value = '';
        none.textContent = t(showRule.sources.length ? 'COM_REGFORMS_Q_COND_NONE' : 'COM_REGFORMS_Q_COND_NONE_EMPTY');
        ruleSource.appendChild(none);
        const groups = {};
        showRule.sources.forEach((s) => {
            if (!groups[s.form]) {
                groups[s.form] = document.createElement('optgroup');
                groups[s.form].label = s.form;
                ruleSource.appendChild(groups[s.form]);
            }
            const opt = document.createElement('option');
            opt.value = s.id;
            opt.textContent = s.label;
            groups[s.form].appendChild(opt);
        });
        if (stored && !sourceById(stored)) {
            const opt = flagged(t('COM_REGFORMS_Q_COND_SOURCE_GONE'));
            opt.value = stored;
            ruleSource.insertBefore(opt, none.nextSibling);
        }
        ruleSource.value = stored;
        flagSelect(ruleSource, t('COM_REGFORMS_Q_NOT_AVAILABLE'), t('COM_REGFORMS_Q_COND_SOURCE_GONE_TITLE'));
        fillRuleOps(sourceById(stored), rule.op || '');
        fillRuleColumns(sourceById(stored), rule.column || '');
        fillRuleValues(sourceById(stored), rule.value || '');
    }

    if (ruleSource) {
        fillRuleSources();
        if (showRule.blocked) {
            document.getElementById('showRuleHelp').textContent = showRule.blocked;
            [ruleSource, ruleColumn, ruleOp, ruleValue].forEach((s) => { s.disabled = true; });
        }
        ruleSource.addEventListener('change', () => {
            const source = sourceById(ruleSource.value);
            flagSelect(ruleSource, t('COM_REGFORMS_Q_NOT_AVAILABLE'), '');
            fillRuleOps(source, source ? source.ops[0] : '');
            fillRuleColumns(source, '');
            fillRuleValues(source, '');
        });
        ruleColumn.addEventListener('change', () => {
            flagSelect(ruleColumn, t('COM_REGFORMS_Q_NOT_AVAILABLE'), '');
            fillRuleValues(sourceById(ruleSource.value), '');
        });
        ruleValue.addEventListener('change', flagRuleValues);
        // Switching between one choice and a set keeps what was chosen
        ruleOp.addEventListener('change', () => fillRuleValues(sourceById(ruleSource.value), ruleValues()));
        RegForms.DirtyForm.addCheck(function() {
            if (!ruleSource.value) return [];
            const missing = (s) => !!(s.options[s.selectedIndex] && s.options[s.selectedIndex].dataset.missing);
            if (missing(ruleSource)) return [t('COM_REGFORMS_Q_COND_ERR_SOURCE')];
            if (missing(ruleOp)) return [t('COM_REGFORMS_Q_COND_ERR_OP')];
            const source = sourceById(ruleSource.value);
            if (source && source.columns) {
                if (!ruleColumn.value) return [t('COM_REGFORMS_Q_COND_ERR_COLUMN')];
                if (missing(ruleColumn)) return [t('COM_REGFORMS_Q_COND_ERR_COLUMN_GONE')];
            }
            const values = ruleValues();
            if (!values.length) return [t('COM_REGFORMS_Q_COND_ERR_VALUE')];
            const gone = Array.from(ruleValue.selectedOptions).find((o) => o.dataset.missing);
            if (gone) return [t(source && source.columns ? 'COM_REGFORMS_Q_COND_ERR_NOT_IN_COLUMN' : 'COM_REGFORMS_Q_COND_ERR_NOT_A_CHOICE', gone.value)];
            return [];
        });
    }

    /** Write the rule into the config JSON (or take it out). */
    function serializeShowRule() {
        if (!ruleSource) return;
        let config = {};
        try {
            const existing = configTextarea.value.trim();
            if (existing) config = JSON.parse(existing);
        } catch (e) { return; }   // not JSON: the server refuses it as before
        if (ruleSource.value) {
            config.showWhen = { fieldId: parseInt(ruleSource.value, 10), op: ruleOp.value, value: isSetOp() ? ruleValues() : (ruleValues()[0] || '') };
            if (sourceById(ruleSource.value)?.columns && ruleColumn.value) config.showWhen.column = parseInt(ruleColumn.value, 10);
        } else if ('showWhen' in config) {
            delete config.showWhen;
        } else {
            return;
        }
        configTextarea.value = JSON.stringify(config, null, 2);
    }

    // --- Prefill (#79; was Fill from): field_config.fillFrom = {fieldId, mode} ---
    // The questions of the earlier forms of this question's type; a stored one that is not among them (deleted, moved,
    // another type) stays selected, flagged, and blocks Save.
    const fillData = (Joomla.getOptions('com_regforms.formfield') || {}).fillFrom || { fill: null, sources: [], modes: {} };
    const fillSource = document.getElementById('fillFromSource');
    const fillMode = document.getElementById('fillFromMode');
    const fillHint = document.getElementById('fillFromHint');
    const fillSourceById = (id) => fillData.sources.find((s) => String(s.id) === String(id)) || null;

    // Display only and Write back keep one copy: they take the question the answer comes from, not another copy
    const oneCopy = () => ['display', 'writeback'].includes(fillMode.value);

    function fillSources() {
        const type = fieldTypeSelect.value;
        const current = fillSource.options.length ? fillSource.value : (fillData.fill ? String(fillData.fill.fieldId) : '');
        const offered = fillData.sources.filter((s) => s.type === type && !(oneCopy() && s.oneCopy));
        fillSource.textContent = '';
        const none = document.createElement('option');
        none.value = '';
        // P20: nothing on an earlier form fits: the select says so and is off (a stored one that no longer fits stays, flagged)
        const typeName = fieldTypeSelect.options[fieldTypeSelect.selectedIndex]?.textContent.trim() || type;
        none.textContent = offered.length ? t('COM_REGFORMS_Q_PREFILL_NONE') : t('COM_REGFORMS_Q_PREFILL_NONE_EMPTY', typeName);
        fillSource.appendChild(none);
        const groups = {};
        offered.forEach((s) => {
            if (!groups[s.form]) {
                groups[s.form] = document.createElement('optgroup');
                groups[s.form].label = s.form;
                fillSource.appendChild(groups[s.form]);
            }
            const opt = document.createElement('option');
            opt.value = s.id;
            opt.textContent = s.text;
            groups[s.form].appendChild(opt);
        });
        if (current && !offered.some((s) => String(s.id) === current)) {
            const opt = flagged(t('COM_REGFORMS_Q_PREFILL_SOURCE_GONE'));
            opt.value = current;
            fillSource.insertBefore(opt, none.nextSibling);
        }
        fillSource.value = current;
        const nothing = !offered.length && !current;
        fillSource.disabled = nothing;
        fillMode.disabled = nothing;
        flagSelect(fillSource, t('COM_REGFORMS_Q_NOT_AVAILABLE'), t('COM_REGFORMS_Q_PREFILL_SOURCE_GONE_TITLE'));
        fillModeChanged();
    }

    const MODE_HELP = { start: 'COM_REGFORMS_Q_MODE_START_DESC', display: 'COM_REGFORMS_Q_MODE_DISPLAY_DESC', writeback: 'COM_REGFORMS_Q_MODE_WRITEBACK_DESC' };
    const requiredInputs = () => Array.from(document.querySelectorAll('input[name="jform[required]"]'));

    /** Help, the choices hint, Required (not for Display only) and the Write back warning follow the mode and question. */
    function fillModeChanged() {
        const active = !!fillSource.value;
        document.getElementById('fillFromModeHelp').textContent = MODE_HELP[fillMode.value] ? t(MODE_HELP[fillMode.value]) : '';
        const display = active && fillMode.value === 'display';
        requiredInputs().forEach((i) => {
            if (display && !i.dataset.fillDisabled) { i.dataset.fillDisabled = '1'; i.disabled = true; }
            if (!display && i.dataset.fillDisabled) { delete i.dataset.fillDisabled; i.disabled = false; }
        });
        // Display only: the Required switch makes way for the line saying it does not apply
        document.getElementById('fillFromRequiredNote')?.classList.toggle('regforms-hidden', !display || noAnswer());
        document.getElementById('requiredGroup')?.classList.toggle('regforms-hidden', display || noAnswer());
        const warning = active && fillMode.value === 'writeback' ? (fillData.warnings || {})[fillSource.value] || '' : '';
        const warn = document.getElementById('fillFromWarning');
        warn.textContent = warning;
        warn.classList.toggle('regforms-hidden', !warning);
        fillChoiceHint();
    }

    /** Choices of the chosen question that this one lacks: an answer with one of them is not filled in. */
    function fillChoiceHint() {
        const source = fillSourceById(fillSource.value);
        const own = Array.from(document.querySelectorAll('#optionsList .option-input')).map((i) => i.value.trim()).filter(Boolean);
        const choice = ['MULTIPLE_CHOICE', 'CHECKBOX', 'LIST', 'RANK'].includes(fieldTypeSelect.value);
        // Display only and Write back use the earlier question's choices: nothing goes missing
        const missing = source && choice && !oneCopy() ? source.options.filter((o) => !own.includes(o)) : [];
        fillHint.textContent = missing.length
            ? t('COM_REGFORMS_Q_PREFILL_MISSING_CHOICES', source.label, missing.map((m) => '"' + m + '"').join(', '))
            : '';
        fillHint.classList.toggle('regforms-hidden', !missing.length);
    }

    if (fillSource) {
        Object.entries(fillData.modes).forEach(([value, label]) => {
            const opt = document.createElement('option');
            opt.value = value;
            opt.textContent = label;
            fillMode.appendChild(opt);
        });
        fillMode.value = (fillData.fill && fillData.fill.mode in fillData.modes) ? fillData.fill.mode : 'start';
        fillSources();
        // The options list is built further down: check the choices once it is, and whenever it changes
        setTimeout(fillChoiceHint, 0);
        fillSource.addEventListener('change', () => { flagSelect(fillSource, t('COM_REGFORMS_Q_NOT_AVAILABLE'), ''); fillModeChanged(); });
        fillMode.addEventListener('change', fillSources);
        fieldTypeSelect.addEventListener('change', fillSources);
        const optionsListEl = document.getElementById('optionsList');
        optionsListEl?.addEventListener('input', fillChoiceHint);
        if (optionsListEl) new MutationObserver(fillChoiceHint).observe(optionsListEl, { childList: true });
        RegForms.DirtyForm.addCheck(function() {
            const opt = fillSource.options[fillSource.selectedIndex];
            if (fillSource.value && opt && opt.dataset.missing) {
                return [t('COM_REGFORMS_Q_PREFILL_ERR_SOURCE')];
            }
            // Multi-column questions (13b step 5c): the same column codes and the same key column, as the server checks
            const source = fillSourceById(fillSource.value);
            if (source && source.columns && mcEditor && fieldTypeSelect.value === 'MULTI_COLUMN') {
                const table = mcEditor.table();
                const codes = table.columns.map((c) => c.code).sort();
                const key = (table.columns.find((c) => c.id === table.key) || {}).code || null;
                if (JSON.stringify(codes) !== JSON.stringify([...source.columns.codes].sort()) || key !== source.columns.key) {
                    return [t('COM_REGFORMS_Q_PREFILL_ERR_COLUMNS', source.label)];
                }
            }
            return [];
        });
    }

    /** Write the setting into the config JSON (or take it out). */
    function serializeFillFrom() {
        if (!fillSource) return;
        let config = {};
        try {
            const existing = configTextarea.value.trim();
            if (existing) config = JSON.parse(existing);
        } catch (e) { return; }   // not JSON: the server refuses it as before
        const id = parseInt(fillSource.value, 10);
        if (id) {
            config.fillFrom = { fieldId: id, mode: fillMode.value || 'start' };
        } else if ('fillFrom' in config) {
            delete config.fillFrom;
        } else {
            return;
        }
        configTextarea.value = JSON.stringify(config, null, 2);
    }

    // --- Shared timeslots (Phase 13c): field_config.sharedWith = the ids of the other questions ---
    // Offered: the schedule questions of other self-schedule forms with Single Timeslot Selection, one per division,
    // that share with no other list. A stored one that no longer qualifies stays listed, flagged, and blocks Save.
    const sharedData = (Joomla.getOptions('com_regforms.formfield') || {}).sharedSlots || { members: [], candidates: [], division: 0, blocked: null };
    const sharedList = document.getElementById('sharedSlotsList');
    const sharedAdd = document.getElementById('sharedSlotsAdd');
    let sharedMembers = sharedData.members.slice();

    function renderShared() {
        sharedList.textContent = '';
        sharedMembers.forEach((m) => {
            const row = document.createElement('div');
            row.className = 'rf-dense-row shared-slot-row';
            row.dataset.id = m.id;
            const name = document.createElement('span');
            name.className = 'shared-slot-name';
            name.textContent = m.text;
            row.appendChild(name);
            if (m.problem) {
                const chip = document.createElement('span');
                chip.className = 'badge rf-chip rf-error';
                chip.textContent = t('COM_REGFORMS_Q_NOT_AVAILABLE');
                chip.title = m.problem;
                row.appendChild(chip);
            }
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm rf-btn-danger rf-icon-btn remove-shared-slot-btn';
            remove.title = t('COM_REGFORMS_Q_SHARED_REMOVE');
            remove.setAttribute('aria-label', t('COM_REGFORMS_Q_SHARED_REMOVE_LABEL', m.text));
            remove.innerHTML = '<span class="icon-trash" aria-hidden="true"></span>';
            remove.addEventListener('click', () => {
                sharedMembers = sharedMembers.filter((x) => x !== m);
                renderShared();
            });
            row.appendChild(remove);
            sharedList.appendChild(row);
        });

        // One question per division: this one's and the listed ones' divisions are taken
        const used = new Set([sharedData.division, ...sharedMembers.map((m) => m.division)]);
        const offered = sharedData.candidates.filter((c) => !c.busy && !used.has(c.division));
        sharedAdd.textContent = '';
        const none = document.createElement('option');
        none.value = '';
        none.textContent = t(offered.length ? 'COM_REGFORMS_Q_SHARED_ADD' : 'COM_REGFORMS_Q_SHARED_NONE');
        sharedAdd.appendChild(none);
        const groups = {};
        offered.forEach((c) => {
            if (!groups[c.form]) {
                groups[c.form] = document.createElement('optgroup');
                groups[c.form].label = c.form;
                sharedAdd.appendChild(groups[c.form]);
            }
            const opt = document.createElement('option');
            opt.value = c.id;
            opt.textContent = c.text;
            groups[c.form].appendChild(opt);
        });
        sharedAdd.value = '';
        sharedAdd.disabled = !offered.length;

        // The questions a save writes to (not one that is not available)
        const note = document.getElementById('sharedSlotsNote');
        const written = sharedMembers.filter((m) => !m.problem);
        note.textContent = written.length ? t('COM_REGFORMS_Q_SHARED_NOTE', written.map((m) => '"' + m.text + '"').join(', ')) : '';
        note.classList.toggle('regforms-hidden', !written.length);
    }

    if (sharedList && sharedAdd) {
        if (sharedData.blocked) {
            const blocked = document.getElementById('sharedSlotsBlocked');
            blocked.textContent = sharedData.blocked;
            blocked.classList.remove('regforms-hidden');
            sharedAdd.closest('.rf-event-select').classList.add('regforms-hidden');
        }
        renderShared();
        sharedAdd.addEventListener('change', () => {
            const c = sharedData.candidates.find((x) => String(x.id) === sharedAdd.value);
            if (c) sharedMembers.push({ id: c.id, text: c.text, division: c.division, problem: null });
            renderShared();
        });
        // The save's words: a listed question that is not available, or a form that cannot share
        RegForms.DirtyForm.addCheck(function() {
            if (fieldTypeSelect.value !== 'SCHEDULE' || !sharedMembers.length) return [];
            if (sharedData.blocked) return [sharedData.blocked];
            const gone = sharedMembers.find((m) => m.problem);
            return gone ? [gone.problem] : [];
        });
    }

    /** Write the list into the config JSON (or take it out; a question of another type has none). */
    function serializeShared() {
        if (!sharedList) return;
        let config = {};
        try {
            const existing = configTextarea.value.trim();
            if (existing) config = JSON.parse(existing);
        } catch (e) { return; }   // not JSON: the server refuses it as before
        if (fieldTypeSelect.value === 'SCHEDULE' && sharedMembers.length) {
            config.sharedWith = sharedMembers.map((m) => m.id);
        } else if ('sharedWith' in config) {
            delete config.sharedWith;
        } else {
            return;
        }
        configTextarea.value = JSON.stringify(config, null, 2);
    }

    // --- Field code (name) auto-generation from label ---
    const labelField = document.getElementById('jform_label');
    const nameField = document.getElementById('jform_name');
    let nameManuallyEdited = !!(nameField && nameField.value.trim());

    function toSlug(str) {
        return str.toLowerCase()
            .replace(/[^a-z0-9\-]/g, '-')
            .replace(/-+/g, '-')
            .replace(/^-|-$/g, '');
    }

    if (labelField && nameField) {
        labelField.addEventListener('input', function() {
            if (!nameManuallyEdited) {
                nameField.value = toSlug(labelField.value);
            }
        });

        nameField.addEventListener('input', function() {
            const pos = nameField.selectionStart;
            const original = nameField.value;
            nameField.value = toSlug(original);
            nameManuallyEdited = nameField.value.length > 0;
            const diff = original.length - nameField.value.length;
            nameField.selectionStart = nameField.selectionEnd = Math.max(0, pos - diff);
        });

        nameField.addEventListener('keydown', function(e) {
            if (e.key === ' ') {
                e.preventDefault();
            }
        });
    }

    // Field types that need each editor
    const choiceTypes = ['MULTIPLE_CHOICE', 'CHECKBOX', 'LIST', 'RANK'];
    const numberTypes = ['NUMBER'];
    const gridTypes = ['GRID', 'CHECKBOX_GRID'];
    const scaleTypes = ['SCALE'];
    const mediaTypes = ['IMAGE', 'VIDEO'];
    const scheduleTypes = ['SCHEDULE'];
    const tableTypes = ['MULTI_COLUMN'];

    // Multi-column question: columns and rows (media/js/multi-column-editor.js)
    const mcEditor = document.getElementById('mcColumns')
        ? RegForms.MultiColumnEditor.init({ configTextarea })
        : null;
    if (mcEditor) {
        RegForms.DirtyForm.addCheck(function() {
            return fieldTypeSelect.value === 'MULTI_COLUMN' ? mcEditor.problems() : [];
        });
    }

    // Required follows the type in fillModeChanged() (Prefill's sources follow the type too)
    function showTypeEditors(type) {
        document.getElementById('tableColumnsSection')?.classList.toggle('regforms-hidden', !tableTypes.includes(type));
        document.getElementById('tableRowsSection')?.classList.toggle('regforms-hidden', !tableTypes.includes(type));
        if (mcEditor && tableTypes.includes(type)) mcEditor.ensure();
        optionsSection.classList.toggle('regforms-hidden', !choiceTypes.includes(type));
        numberSection.classList.toggle('regforms-hidden', !numberTypes.includes(type));
        gridSection.classList.toggle('regforms-hidden', !gridTypes.includes(type));
        scaleSection.classList.toggle('regforms-hidden', !scaleTypes.includes(type));
        mediaSection.classList.toggle('regforms-hidden', !mediaTypes.includes(type));
        scheduleSection.classList.toggle('regforms-hidden', !scheduleTypes.includes(type));
    }

    fieldTypeSelect.addEventListener('change', function() {
        showTypeEditors(this.value);
    });

    showTypeEditors(fieldTypeSelect.value);

    // --- Options editor with drag-and-drop reordering ---
    let draggedOption = null;

    // focus: only when the admin clicks Add Option (not when loading or pasting options)
    function addOptionRow(value, limit, focus = false) {
        const row = document.createElement('div');
        row.className = 'option-row rf-dense-row';
        // Hidden tournament: read-only, no reordering (the list sits in the locked fieldset)
        const locked = !!document.querySelector('#adminForm fieldset.rf-locked');
        row.draggable = !locked;

        const handle = document.createElement('span');
        handle.className = 'drag-handle' + (locked ? ' regforms-hidden' : '');
        handle.title = t('COM_REGFORMS_TREE_DRAG');
        handle.innerHTML = '&#x2630;';

        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'form-control form-control-sm option-input';
        input.value = value || '';
        input.placeholder = t('COM_REGFORMS_Q_OPTION_TEXT');
        input.setAttribute('aria-label', t('COM_REGFORMS_Q_OPTION_TEXT'));

        const limitInput = document.createElement('input');
        limitInput.type = 'number';
        limitInput.className = 'form-control form-control-sm option-limit';
        limitInput.value = (limit !== undefined && limit !== null) ? limit : 0;
        limitInput.min = 0;
        limitInput.placeholder = '0';
        limitInput.title = t('COM_REGFORMS_Q_OPTION_LIMIT');
        limitInput.setAttribute('aria-label', t('COM_REGFORMS_Q_OPTION_LIMIT'));

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'btn btn-sm rf-btn-danger rf-icon-btn';
        removeBtn.title = t('COM_REGFORMS_Q_REMOVE_OPTION');
        removeBtn.setAttribute('aria-label', t('COM_REGFORMS_Q_REMOVE_OPTION'));
        removeBtn.innerHTML = '<span class="icon-trash" aria-hidden="true"></span>';
        removeBtn.onclick = function() { row.remove(); };

        row.appendChild(handle);
        row.appendChild(input);
        row.appendChild(limitInput);
        row.appendChild(removeBtn);

        row.addEventListener('dragstart', function(e) {
            draggedOption = row;
            row.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move';
        });
        row.addEventListener('dragend', function() {
            row.classList.remove('dragging');
            draggedOption = null;
        });

        optionsList.appendChild(row);
        if (focus) input.focus();
    }

    optionsList.addEventListener('dragover', function(e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        const target = e.target.closest('.option-row');
        if (target && target !== draggedOption) {
            const rect = target.getBoundingClientRect();
            const midY = rect.top + rect.height / 2;
            if (e.clientY < midY) {
                optionsList.insertBefore(draggedOption, target);
            } else {
                optionsList.insertBefore(draggedOption, target.nextSibling);
            }
        }
    });

    optionsList.addEventListener('drop', function(e) {
        e.preventDefault();
    });

    function sortOptionsAlphabetically() {
        const rows = Array.from(optionsList.querySelectorAll('.option-row'));
        rows.sort(function(a, b) {
            const va = a.querySelector('.option-input').value.toLowerCase();
            const vb = b.querySelector('.option-input').value.toLowerCase();
            return va.localeCompare(vb, undefined, { numeric: true, sensitivity: 'base' });
        });
        rows.forEach(function(row) { optionsList.appendChild(row); });
    }

    // --- Paste from spreadsheet ---
    function togglePastePanel() {
        document.getElementById('pastePanel').classList.toggle('regforms-hidden');
        resetReplace();
    }

    // P24: Replace with options already listed asks first, on the button itself: the first click says how many go,
    // the second replaces them
    const replaceBtn = document.getElementById('pasteReplaceBtn');
    const replaceWarning = document.getElementById('pasteReplaceWarning');
    function resetReplace() {
        delete replaceBtn.dataset.armed;
        replaceBtn.querySelector('.rf-btn-text').textContent = t('COM_REGFORMS_FD_PASTE_REPLACE');
        replaceBtn.classList.replace('btn-danger', 'btn-primary');
        replaceWarning.classList.add('regforms-hidden');
    }
    function replaceClicked() {
        const listed = Array.from(optionsList.querySelectorAll('.option-input')).filter((i) => i.value.trim() !== '').length;
        if (listed && !replaceBtn.dataset.armed && document.getElementById('pasteInput').value.trim()) {
            replaceBtn.dataset.armed = '1';
            replaceBtn.querySelector('.rf-btn-text').textContent = plural('COM_REGFORMS_Q_REPLACE_N', listed);
            replaceBtn.classList.replace('btn-primary', 'btn-danger');
            replaceWarning.textContent = plural('COM_REGFORMS_Q_REPLACE_WARNING', listed);
            replaceWarning.classList.remove('regforms-hidden');
            return;
        }
        importPastedOptions(false);
        resetReplace();
    }

    function importPastedOptions(append) {
        const raw = document.getElementById('pasteInput').value.trim();
        if (!raw) return;

        const rowSepSelect = document.getElementById('pasteSeparator').value;
        const colSepSelect = document.getElementById('pasteColumnSeparator').value;

        // Determine row separator
        let rows;
        if (rowSepSelect === 'auto') {
            // Auto-detect: try newline first (most common from spreadsheets)
            if (raw.includes('\n')) {
                rows = raw.split('\n');
            } else if (raw.includes(';') && !raw.includes('\t') && !raw.includes(',')) {
                rows = raw.split(';');
            } else if (raw.includes(',') && !raw.includes('\t')) {
                rows = raw.split(',');
            } else if (raw.includes('\t')) {
                // Single line with tabs — likely one row with columns, treat as single option with columns
                rows = [raw];
            } else {
                rows = [raw];
            }
        } else {
            const sepMap = { newline: '\n', comma: ',', tab: '\t', semicolon: ';', pipe: '|' };
            rows = raw.split(sepMap[rowSepSelect]);
        }

        // Determine column separator for limit column
        function splitColumns(row) {
            if (colSepSelect === 'auto') {
                // Auto-detect column separator: tab is most common from spreadsheet copy
                if (row.includes('\t')) return row.split('\t');
                // Only split on comma/semicolon/pipe if the row has exactly one of them followed by a number
                for (const sep of [',', ';', '|']) {
                    const parts = row.split(sep);
                    if (parts.length === 2 && parts[1].trim().match(/^\d+$/)) {
                        return parts;
                    }
                }
                return [row];
            }
            const sepMap = { tab: '\t', comma: ',', semicolon: ';', pipe: '|' };
            return row.split(sepMap[colSepSelect]);
        }

        if (!append) {
            optionsList.innerHTML = '';
        }

        rows.forEach(function(row) {
            row = row.trim();
            if (!row) return;
            const cols = splitColumns(row);
            const optionText = cols[0].trim();
            const limit = cols.length > 1 ? parseInt(cols[1].trim()) || 0 : 0;
            if (optionText) {
                addOptionRow(optionText, limit);
            }
        });

        // Clear paste input and hide panel
        document.getElementById('pasteInput').value = '';
        document.getElementById('pastePanel').classList.add('regforms-hidden');
    }

    document.getElementById('addOptionBtn').addEventListener('click', function() { addOptionRow('', 0, true); });
    document.getElementById('sortOptionsBtn').addEventListener('click', sortOptionsAlphabetically);
    document.getElementById('togglePasteBtn').addEventListener('click', togglePastePanel);
    document.getElementById('pasteCancelBtn').addEventListener('click', togglePastePanel);
    replaceBtn.addEventListener('click', replaceClicked);
    document.getElementById('pasteInput').addEventListener('input', resetReplace);
    document.getElementById('pasteAppendBtn').addEventListener('click', function() { importPastedOptions(true); });

    // --- Load existing options with limits ---
    const existingOptions = optionsTextarea.value.trim();
    if (existingOptions) {
        existingOptions.split('\n').forEach(function(opt) {
            opt = opt.trim();
            if (opt) {
                const limit = existingOptionLimits[opt] || 0;
                addOptionRow(opt, limit);
            }
        });
    }

    // Load existing grid/scale config
    try {
        const existingConfig = configTextarea.value.trim();
        if (existingConfig) {
            const config = JSON.parse(existingConfig);
            if (config.rows) document.getElementById('gridRows').value = config.rows.join('\n');
            if (config.columns) document.getElementById('gridColumns').value = config.columns.join('\n');
            if (config.min !== undefined) {
                document.getElementById('scaleMin').value = config.min;
                document.getElementById('numberMin').value = config.min;
            }
            if (config.max !== undefined) {
                document.getElementById('scaleMax').value = config.max;
                document.getElementById('numberMax').value = config.max;
            }
            if (config.scaleLabelLow) document.getElementById('scaleLabelLow').value = config.scaleLabelLow;
            if (config.scaleLabelHigh) document.getElementById('scaleLabelHigh').value = config.scaleLabelHigh;
            if (config.mediaUrl) document.getElementById('mediaUrl').value = config.mediaUrl;
            // Schedule fields are loaded from PHP-rendered inputs, no JS init needed
        }
    } catch(e) { /* ignore parse errors for fresh fields */ }

    // --- Serialize editors to hidden fields before submit ---
    document.getElementById('adminForm').addEventListener('submit', function() {
        serializeEditors();
    });

    const origSubmitbutton = window.Joomla?.submitbutton;
    window.Joomla = window.Joomla || {};
    window.Joomla.submitbutton = function(task) {
        serializeEditors();
        if (origSubmitbutton) {
            origSubmitbutton(task);
        } else {
            Joomla.submitform(task, document.getElementById('adminForm'));
        }
    };

    RegForms.DirtyForm.addSerializer(function() { serializeEditors(); });

    function serializeEditors() {
        serializeTypeEditors();
        serializeFillFrom();
        serializeShowRule();
        serializeShared();
    }

    function serializeTypeEditors() {
        const type = fieldTypeSelect.value;

        // Serialize options and option limits
        if (choiceTypes.includes(type)) {
            const rows = Array.from(optionsList.querySelectorAll('.option-row'));
            const opts = [];
            const limits = {};

            rows.forEach(function(row) {
                const text = row.querySelector('.option-input').value.trim();
                const limit = parseInt(row.querySelector('.option-limit').value) || 0;
                if (text) {
                    opts.push(text);
                    if (limit > 0) {
                        limits[text] = limit;
                    }
                }
            });

            optionsTextarea.value = JSON.stringify(opts);

            // Merge option limits into field_config
            let config = {};
            try {
                const existing = configTextarea.value.trim();
                if (existing) config = JSON.parse(existing);
            } catch(e) { config = {}; }

            delete config.table;   // a table belongs to the multi-column question only

            // A ranking always contains every option, so capacity limits do not apply to RANK
            if (Object.keys(limits).length > 0 && type !== 'RANK') {
                config.optionLimits = limits;
            } else {
                delete config.optionLimits;
            }
            configTextarea.value = JSON.stringify(config, null, 2);
            return; // config already serialized
        }

        // Serialize field_config based on type
        let config = {};

        try {
            const existing = configTextarea.value.trim();
            if (existing) config = JSON.parse(existing);
        } catch(e) { config = {}; }

        if (tableTypes.includes(type)) {
            // The rows are the choices: nothing in the options list, nothing from an earlier type's option limits
            optionsTextarea.value = '';
            delete config.optionLimits;
            mcEditor.serialize(config);
            configTextarea.value = JSON.stringify(config, null, 2);
            return;
        }
        delete config.table;

        if (numberTypes.includes(type)) {
            const minVal = document.getElementById('numberMin').value;
            const maxVal = document.getElementById('numberMax').value;
            if (minVal !== '') config.min = parseInt(minVal);
            if (maxVal !== '') config.max = parseInt(maxVal);
        }

        if (gridTypes.includes(type)) {
            const rows = document.getElementById('gridRows').value.trim().split('\n').filter(Boolean);
            const columns = document.getElementById('gridColumns').value.trim().split('\n').filter(Boolean);
            config.rows = rows;
            config.columns = columns;
        }

        if (scaleTypes.includes(type)) {
            config.min = parseInt(document.getElementById('scaleMin').value) || 1;
            config.max = parseInt(document.getElementById('scaleMax').value) || 5;
            config.scaleLabelLow = document.getElementById('scaleLabelLow').value || '';
            config.scaleLabelHigh = document.getElementById('scaleLabelHigh').value || '';
        }

        if (mediaTypes.includes(type)) {
            config.mediaUrl = document.getElementById('mediaUrl').value || '';
        }

        if (scheduleTypes.includes(type)) {
            config = {};
            config.fullName = document.getElementById('schedEventFullName').value.trim();
            config.abbreviation = document.getElementById('schedEventAbbr').value.trim();
            config.length = parseInt(document.getElementById('schedEventLength').value) || 30;
            config.passingTime = parseInt(document.getElementById('schedEventPassing').value) || 0;
            if (document.getElementById('schedAllowConflicts').checked) config.allowConflicts = true;
            if (document.getElementById('schedTimePreference').value === 'cluster') config.timePreference = 'cluster';

            const timeslots = [];
            document.querySelectorAll('#schedTimeslotList .timeslot-row').forEach(function(row) {
                const day = (row.dataset.day || '').trim();   // P15: no Day input; a stored day is kept
                const time = row.querySelector('.ts-time')?.value?.trim() || '';
                const capRaw = parseInt(row.querySelector('.ts-capacity')?.value, 10);
                const capacity = Number.isNaN(capRaw) || capRaw < 0 ? 1 : capRaw;
                if (time) {
                    timeslots.push({
                        day: day,
                        startTime: time,
                        capacity: capacity
                    });
                }
            });
            config.timeslots = timeslots;
        }

        if (Object.keys(config).length > 0) {
            configTextarea.value = JSON.stringify(config, null, 2);
        }
    }

    // --- Schedule timeslot row management ---
    /** A timeslot row from the page's template (P15: no Day input; a stored day stays in data-day). */
    function createSchedTimeslotRow(day, time, capacity) {
        const row = document.getElementById('tplSchedTimeslotRow').content.firstElementChild.cloneNode(true);
        // Values set as properties (not interpolated into HTML) so pasted text cannot inject markup
        row.querySelector('.ts-time').value = time || '';
        const cap = parseInt(capacity, 10);
        row.querySelector('.ts-capacity').value = Number.isNaN(cap) || cap < 0 ? 1 : cap;
        row.dataset.day = day || '';
        return row;
    }

    function importSchedTimeslots(text, append) {
        if (!text.trim()) return;
        const list = document.getElementById('schedTimeslotList');
        if (!append) list.innerHTML = '';

        text.split('\n').forEach(function(line) {
            line = line.trim();
            if (!line) return;
            let cols;
            if (line.includes('\t')) {
                cols = line.split('\t');
            } else {
                const parts = line.split(/\s+/);
                cols = [parts[0], parts[1] || '', parts.slice(2).join(' ')];
            }
            const time = (cols[0] || '').trim();
            const capRaw = parseInt((cols[1] || '').trim(), 10);
            const capacity = Number.isNaN(capRaw) ? 1 : capRaw;
            list.appendChild(createSchedTimeslotRow('', time, capacity));   // P15: a third column is not read
        });

        document.getElementById('schedPastePanel').classList.add('regforms-hidden');
        document.getElementById('schedPasteInput').value = '';
    }

    var addSchedBtn = document.getElementById('addSchedTimeslotBtn');
    if (addSchedBtn) {
        addSchedBtn.addEventListener('click', function() {
            document.getElementById('schedTimeslotList').appendChild(createSchedTimeslotRow('', '', 1));
        });
    }

    var toggleSchedPaste = document.getElementById('toggleSchedPasteBtn');
    if (toggleSchedPaste) {
        toggleSchedPaste.addEventListener('click', function() {
            document.getElementById('schedPastePanel').classList.toggle('regforms-hidden');
        });
    }

    var schedPasteReplace = document.getElementById('schedPasteReplaceBtn');
    if (schedPasteReplace) {
        schedPasteReplace.addEventListener('click', function() {
            importSchedTimeslots(document.getElementById('schedPasteInput').value, false);
        });
    }

    var schedPasteAppend = document.getElementById('schedPasteAppendBtn');
    if (schedPasteAppend) {
        schedPasteAppend.addEventListener('click', function() {
            importSchedTimeslots(document.getElementById('schedPasteInput').value, true);
        });
    }

    document.addEventListener('click', function(e) {
        var rmBtn = e.target.closest('.remove-sched-ts-btn');
        if (rmBtn) {
            rmBtn.closest('.timeslot-row').remove();
        }
    });
});
