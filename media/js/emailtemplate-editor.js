/**
 * Email template editor (admin emailtemplate edit page): recipients list (fields by id), placeholder insert/copy
 * buttons, and placeholder validation before save. Data from PHP:
 * Joomla.getOptions('com_regforms.emailtemplate').
 */
document.addEventListener('DOMContentLoaded', function() {
    // Two recipient lists: the template's, and its Failures and bounces notice's
    const sections = [
        { rows: document.getElementById('recipientRows'), textarea: document.getElementById('jform_recipient_fields'), add: 'addRecipientBtn' },
        { rows: document.getElementById('failureRecipientRows'), textarea: document.getElementById('jform_failure_recipient_fields'), add: 'addFailureRecipientBtn' },
    ].filter(function(s) { return s.rows && s.textarea; });
    const failurePlaceholders = new Set(Joomla.getOptions('com_regforms.emailtemplate')?.failurePlaceholders || []);
    // Data from the Emailtemplate HtmlView
    const options = Joomla.getOptions('com_regforms.emailtemplate') || {};
    const availableEmailFields = options.emailFields || [];
    // Recipients families can change through a Write back question (#80): warned under the row, not refused
    const writeBackWarnings = options.writeBack || {};
    const MISSING = 'missing';

    // Valid placeholders for validation
    const validSimplePlaceholders = new Set(options.validSimple || []);
    const validBlockPlaceholders = new Set(options.validBlock || []);
    const eachChildCodes = options.eachChildCodes || {};
    // Placeholder syntax: the same patterns EmailService resolves with (Placeholders.php)
    const pattern = (name, extra) => new RegExp(options.patterns[name].source, options.patterns[name].flags + (extra || ''));

    // A stored recipient is a field id (0 = flagged: its field no longer exists, `fieldName` says what it was), sent as To or BCC
    function addRecipientRow(recipientRows, fieldId, fieldName, bcc) {
        const tr = document.createElement('tr');

        const tdField = document.createElement('td');
        const selectField = document.createElement('select');
        selectField.className = 'form-select form-select-sm recipient-field';

        // Add blank option
        const blankOpt = document.createElement('option');
        blankOpt.value = '';
        blankOpt.textContent = '— Select field —';
        selectField.appendChild(blankOpt);

        // Group email fields by form title
        const grouped = {};
        availableEmailFields.forEach(function(ef) {
            if (!grouped[ef.form_title]) grouped[ef.form_title] = [];
            grouped[ef.form_title].push(ef);
        });
        let found = false;
        Object.keys(grouped).forEach(function(formTitle) {
            const optgroup = document.createElement('optgroup');
            optgroup.label = formTitle;
            grouped[formTitle].forEach(function(ef) {
                const opt = document.createElement('option');
                opt.value = String(ef.field_id);
                opt.textContent = ef.field_label + ' (' + ef.field_code + ')';
                if (fieldId && Number(ef.field_id) === Number(fieldId)) {
                    opt.selected = true;
                    found = true;
                }
                optgroup.appendChild(opt);
            });
            selectField.appendChild(optgroup);
        });

        // A stored recipient that is not an email field of this form or its parents is shown, flagged, and blocks Save
        const missing = (fieldId || fieldName) && !found;
        if (missing) {
            const lost = document.createElement('option');
            lost.value = MISSING;
            lost.textContent = '⚠ ' + (fieldName || 'field #' + fieldId) + ' (field not found)';
            lost.dataset.fieldName = fieldName || 'field #' + fieldId;
            lost.selected = true;
            selectField.insertBefore(lost, selectField.firstChild);
            const chip = document.createElement('span');
            chip.className = 'badge rf-chip rf-error recipient-missing';
            chip.textContent = 'Field not found';
            // choosing a real field clears the flag
            selectField.addEventListener('change', function() {
                if (selectField.value !== MISSING) chip.remove();
            });
            // select and chip side by side, centred on one line
            const line = document.createElement('div');
            line.className = 'd-flex align-items-center gap-2';
            selectField.classList.add('flex-grow-1');
            line.appendChild(selectField);
            line.appendChild(chip);
            tdField.appendChild(line);
        } else {
            tdField.appendChild(selectField);
        }
        // Its own row under the recipient (only while there is a warning), so the select and the delete button stay on one line
        const warnRow = document.createElement('tr');
        warnRow.className = 'recipient-writeback-row';
        const warnCell = document.createElement('td');
        warnCell.colSpan = 3;
        const warning = document.createElement('p');
        warning.className = 'small rf-admin-warning-text mb-0 recipient-writeback';
        warnCell.appendChild(warning);
        warnRow.appendChild(warnCell);
        const showWarning = function() {
            const text = writeBackWarnings[selectField.value] || '';
            warning.textContent = text;
            if (text && !warnRow.isConnected) {
                tr.after(warnRow);
            } else if (!text && warnRow.isConnected) {
                warnRow.remove();
            }
        };
        selectField.addEventListener('change', showWarning);

        const tdHeader = document.createElement('td');
        const header = document.createElement('select');
        header.className = 'form-select form-select-sm recipient-header';
        header.setAttribute('aria-label', 'Send as');
        [['to', 'To'], ['bcc', 'BCC']].forEach(function(pair) {
            const opt = document.createElement('option');
            opt.value = pair[0];
            opt.textContent = pair[1];
            header.appendChild(opt);
        });
        header.value = bcc ? 'bcc' : 'to';
        tdHeader.appendChild(header);

        const tdActions = document.createElement('td');
        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'btn btn-sm rf-btn-danger rf-icon-btn';
        removeBtn.title = 'Remove recipient';
        removeBtn.setAttribute('aria-label', 'Remove recipient');
        removeBtn.innerHTML = '<span class="icon-trash" aria-hidden="true"></span>';
        removeBtn.onclick = function() { tr.remove(); warnRow.remove(); };
        tdActions.appendChild(removeBtn);

        tr.appendChild(tdField);
        tr.appendChild(tdHeader);
        tr.appendChild(tdActions);
        recipientRows.appendChild(tr);
        showWarning();
    }

    sections.forEach(function(section) {
        document.getElementById(section.add).addEventListener('click', function() { addRecipientRow(section.rows); });

        // Load existing recipients
        try {
            const existing = section.textarea.value.trim();
            if (existing) {
                const recipients = JSON.parse(existing);
                if (Array.isArray(recipients)) {
                    recipients.forEach(function(r) {
                        addRecipientRow(section.rows, Number(r.field_id) || 0, r.field_name || '', !!r.bcc);
                    });
                }
            }
        } catch(e) { /* ignore */ }
    });

    // Serialize recipients before submit
    function serializeRecipients() {
        sections.forEach(function(section) {
            const recipients = [];
            section.rows.querySelectorAll('tr:not(.recipient-writeback-row)').forEach(function(row) {
                const selectField = row.querySelector('.recipient-field');
                const value = selectField.value.trim();
                const bcc = row.querySelector('.recipient-header').value === 'bcc' ? { bcc: true } : {};
                if (value === MISSING) {
                    // kept as it was (flagged); the server refuses it until it is fixed
                    recipients.push(Object.assign({ field_id: 0, field_name: selectField.options[selectField.selectedIndex].dataset.fieldName }, bcc));
                } else if (value) {
                    recipients.push(Object.assign({ field_id: Number(value) }, bcc));
                }
            });
            section.textarea.value = JSON.stringify(recipients);
        });
    }

    // The notice's fields show while Send a Notice is on (the stored text is kept while it is off)
    const failureFields = document.getElementById('failureFields');
    const failureSwitch = () => document.querySelector('input[name="jform[failure_enabled]"]:checked');
    const failureOn = () => (failureSwitch()?.value || '0') === '1';
    function showFailureFields() {
        if (failureFields) failureFields.classList.toggle('regforms-hidden', !failureOn());
    }
    document.querySelectorAll('input[name="jform[failure_enabled]"]').forEach(function(radio) {
        radio.addEventListener('change', showFailureFields);
    });
    showFailureFields();

    document.getElementById('adminForm').addEventListener('submit', serializeRecipients);
    RegForms.DirtyForm.addSerializer(serializeRecipients);

    /** An editor's content: TinyMCE's raw HTML while it is active ([[brackets]] kept), else the textarea's */
    function bodyOf(id) {
        let value = '';
        if (typeof tinymce !== 'undefined') {
            const mce = tinymce.get(id);
            if (mce && !(typeof mce.isHidden === 'function' && mce.isHidden())) {
                value = mce.getContent({ format: 'raw' });
            }
        }
        return value || document.getElementById(id)?.value || '';
    }

    /**
     * Validate all [[placeholder]] tokens in a subject and body: the template's (prefix '') or its notice's ('Notice ').
     * The Failures and bounces placeholders are valid only in the notice. Returns array of invalid placeholder strings.
     */
    function validatePlaceholders(subjectId, bodyId, prefix) {
        const subjectVal = document.getElementById(subjectId)?.value || '';
        const bodyVal = bodyOf(bodyId);
        const inNotice = prefix !== '';
        const isValidSimple = (key) => validSimplePlaceholders.has(key) || (inNotice && failurePlaceholders.has(key));

        const invalid = [];

        // Validate subject — only simple placeholders allowed (no block placeholders)
        const subjectMatches = subjectVal.matchAll(pattern('any', 'g'));
        for (const m of subjectMatches) {
            const key = m[1].trim();
            if (!isValidSimple(key)) {
                invalid.push(prefix + 'Subject: [[' + key + ']]');
            }
        }

        // Validate body — handle #each blocks specially, then validate remaining
        // First, extract and validate content inside #each blocks
        const eachBlockRegex = pattern('each', 'g');
        let bodyOutside = bodyVal;
        let eachMatch;
        while ((eachMatch = eachBlockRegex.exec(bodyVal)) !== null) {
            const formCode = eachMatch[1].trim();
            const innerContent = eachMatch[2];

            // Check the #each form code is valid
            if (!validBlockPlaceholders.has('#each:' + formCode)) {
                invalid.push(prefix + 'Body: [[#each:' + formCode + ']]');
            }

            // Validate placeholders inside #each — these can use child field codes
            const allowedInEach = new Set(eachChildCodes[formCode] || []);
            const innerMatches = innerContent.matchAll(pattern('simple', 'g'));
            for (const im of innerMatches) {
                const innerKey = im[1].trim();
                if (!allowedInEach.has(innerKey) && !isValidSimple(innerKey)) {
                    invalid.push(prefix + 'Body (inside #each:' + formCode + '): [[' + innerKey + ']]');
                }
            }

            // Remove #each block from outside-body so we don't double-validate
            bodyOutside = bodyOutside.replace(eachMatch[0], '');
        }

        // Validate remaining body placeholders
        const bodyMatches = bodyOutside.matchAll(pattern('any', 'g'));
        for (const m of bodyMatches) {
            const key = m[1].trim();
            // Skip closing tags
            if (key.startsWith('/')) continue;
            // Block placeholders
            if (key.startsWith('#')) {
                if (!validBlockPlaceholders.has(key)) {
                    invalid.push(prefix + 'Body: [[' + key + ']]');
                }
                continue;
            }
            // Simple placeholders
            if (!isValidSimple(key)) {
                invalid.push(prefix + 'Body: [[' + key + ']]');
            }
        }

        return invalid;
    }

    // Hook Joomla toolbar
    const origSubmitbutton = window.Joomla?.submitbutton;
    window.Joomla = window.Joomla || {};
    window.Joomla.submitbutton = function(task) {
        // Skip validation for cancel
        if (task === 'emailtemplate.cancel') {
            if (origSubmitbutton) {
                origSubmitbutton(task);
            } else {
                Joomla.submitform(task, document.getElementById('adminForm'));
            }
            return;
        }

        serializeRecipients();

        // At least one To recipient (a question sent as To or a fixed To address; the server checks the addresses), and
        // no recipient whose field is gone; BCC is optional. Same wording as EmailtemplateTable::NO_TO_MESSAGE; the
        // notice's list only while Send a Notice is on (FAILURE_PREFIX).
        const NO_TO = 'Add at least one To recipient: a recipient question sent as To, or a fixed To address.';
        const parsed = JSON.parse(document.getElementById('jform_recipient_fields').value || '[]');
        const noticeParsed = JSON.parse(document.getElementById('jform_failure_recipient_fields')?.value || '[]');
        const hasTo = (rows, fixedId) => rows.some(function(r) { return !r.bcc; }) || (document.getElementById(fixedId)?.value || '').trim() !== '';
        if (!hasTo(parsed, 'jform_fixed_to')) {
            alert(NO_TO);
            return;
        }
        if (failureOn()) {
            if ((document.getElementById('jform_failure_subject')?.value || '').trim() === '' || bodyOf('jform_failure_body').replace(/<[^>]*>/g, '').trim() === '') {
                alert('Failures and bounces: a notice needs a subject and a body.');
                return;
            }
            if (!hasTo(noticeParsed, 'jform_failure_fixed_to')) {
                alert('Failures and bounces: ' + NO_TO.charAt(0).toLowerCase() + NO_TO.slice(1));
                return;
            }
        }
        const gone = parsed.concat(noticeParsed).filter(function(r) { return !r.field_id; });
        if (gone.length > 0) {
            alert('These recipients are not email fields any more: ' + gone.map(function(r) { return r.field_name; }).join(', ')
                + '\n\nChoose another field for each, or remove the row, before saving.');
            return;
        }

        // The Failures and bounces placeholders belong to the notice (same wording as FailureNotice::outsideMessage)
        const outside = [];
        [document.getElementById('jform_subject')?.value || '', bodyOf('jform_body')].forEach(function(text) {
            for (const m of text.matchAll(pattern('simple', 'g'))) {
                const key = m[1].trim();
                if (failurePlaceholders.has(key) && !outside.includes(key)) outside.push(key);
            }
        });
        if (outside.length > 0) {
            alert(outside.map((n) => '[[' + n + ']]').join(', ') + (outside.length === 1 ? ' is' : ' are')
                + ' only for the Failures and bounces section. Use ' + (outside.length === 1 ? 'it' : 'them') + ' in that section\'s subject or body.');
            return;
        }

        // Validate placeholders in subject and body, and in the notice's
        const invalidPlaceholders = validatePlaceholders('jform_subject', 'jform_body', '').concat(validatePlaceholders('jform_failure_subject', 'jform_failure_body', 'Notice '));
        if (invalidPlaceholders.length > 0) {
            alert('The following placeholders are not valid:\n\n' + invalidPlaceholders.join('\n') + '\n\nPlease fix or remove them before saving.');
            return;
        }

        if (origSubmitbutton) {
            origSubmitbutton(task);
        } else {
            Joomla.submitform(task, document.getElementById('adminForm'));
        }
    };

    // Track which field was last focused: a subject (text input) or a body (editor), the template's or its notice's
    let lastFocusedTarget = 'jform_body';
    const SUBJECTS = ['jform_subject', 'jform_failure_subject'];
    const BODIES = ['jform_body', 'jform_failure_body'];
    SUBJECTS.concat(BODIES).forEach(function(id) {
        // the raw textareas take the focus while their editor is toggled off
        document.getElementById(id)?.addEventListener('focus', function() { lastFocusedTarget = id; });
    });

    // Hook into TinyMCE's own event system for reliable focus tracking
    function setupTinyMCEEvents(editor) {
        if (!BODIES.includes(editor.id) || editor.rfTracked) return;
        editor.rfTracked = true;
        editor.on('focus click', function() {
            lastFocusedTarget = editor.id;
        });
    }
    function watchTinyMCE() {
        BODIES.forEach(function(id) {
            const mce = tinymce.get(id);
            if (mce) setupTinyMCEEvents(mce);
        });
        tinymce.on('AddEditor', function(e) {
            e.editor.on('init', function() { setupTinyMCEEvents(e.editor); });
        });
    }

    // Try to attach now, and also listen for future editor init
    if (typeof tinymce !== 'undefined') {
        watchTinyMCE();
    } else {
        // TinyMCE may load after DOMContentLoaded; watch for it
        var tmceCheck = setInterval(function() {
            if (typeof tinymce !== 'undefined') {
                clearInterval(tmceCheck);
                watchTinyMCE();
            }
        }, 200);
        // Stop checking after 10 seconds
        setTimeout(function() { clearInterval(tmceCheck); }, 10000);
    }

    /**
     * Get a live TinyMCE instance if it exists and is in visual (iframe) mode.
     * Returns null when the editor has been toggled off.
     */
    function getActiveTinyMCE(id) {
        if (typeof tinymce === 'undefined') return null;
        var mce = tinymce.get(id);
        if (!mce) return null;
        // TinyMCE.isHidden() returns true when the editor is toggled off
        if (typeof mce.isHidden === 'function' && mce.isHidden()) return null;
        return mce;
    }

    // Placeholder insertion — inserts into whichever field was last focused
    function insertIntoTarget(placeholder) {
        const target = document.getElementById(lastFocusedTarget);
        if (SUBJECTS.includes(lastFocusedTarget) && target) {
            insertAtCursor(target, placeholder);
            return;
        }

        // Use TinyMCE directly if it's active and visible
        var mce = getActiveTinyMCE(lastFocusedTarget);
        if (mce) {
            mce.focus();
            mce.insertContent(placeholder);
            return;
        }

        // Editor is toggled off — insert into the raw textarea
        if (target) {
            insertAtCursor(target, placeholder);
            return;
        }

        // Last resort: insert into subject
        const subject = document.getElementById('jform_subject');
        if (subject) {
            insertAtCursor(subject, placeholder);
        }
    }

    // A mouse press on a placeholder or copy button must not move the focus: focusing the button
    // scrolls a button near the viewport edge into view, the release then lands beside it and the
    // click is lost (it also keeps the caret in the subject/body). Keyboard use is unaffected.
    function keepFocus(button) {
        button.addEventListener('mousedown', function(e) { e.preventDefault(); });
    }

    // Each placeholder button gets a copy button beside it (clicking the placeholder itself inserts it)
    document.querySelectorAll('.placeholder-btn').forEach(function(btn) {
        keepFocus(btn);
        btn.addEventListener('click', function() {
            insertIntoTarget(btn.dataset.placeholder);
        });

        var group = document.createElement('span');
        group.className = 'btn-group placeholder-group mb-1 me-1';
        group.setAttribute('role', 'group');
        btn.classList.remove('mb-1');
        btn.parentNode.insertBefore(group, btn);
        group.appendChild(btn);

        var copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'btn btn-sm rf-btn rf-icon-btn placeholder-copy-btn';
        copyBtn.title = 'Copy ' + btn.dataset.placeholder.trim();
        copyBtn.setAttribute('aria-label', copyBtn.title);
        var icon = document.createElement('span');
        icon.className = 'icon-copy';
        icon.setAttribute('aria-hidden', 'true');
        copyBtn.appendChild(icon);
        keepFocus(copyBtn);
        copyBtn.addEventListener('click', function() {
            navigator.clipboard.writeText(btn.dataset.placeholder).then(function() {
                icon.className = 'icon-check';
                copyBtn.title = 'Copied';
            }, function() {
                // no clipboard access (e.g. a non-HTTPS admin): say so rather than look like it worked
                icon.className = 'icon-times';
                copyBtn.title = 'Copy failed: the browser denied clipboard access';
            }).then(function() {
                setTimeout(function() {
                    icon.className = 'icon-copy';
                    copyBtn.title = 'Copy ' + btn.dataset.placeholder.trim();
                }, 1500);
            });
        });
        group.appendChild(copyBtn);
    });

    function insertAtCursor(el, text) {
        var start = el.selectionStart;
        var end = el.selectionEnd;
        el.value = el.value.substring(0, start) + text + el.value.substring(end);
        el.selectionStart = el.selectionEnd = start + text.length;
        el.focus();
    }
});
