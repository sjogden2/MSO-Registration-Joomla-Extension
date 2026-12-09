/**
 * Email template editor (admin emailtemplate edit page): recipients list, placeholder insert/copy
 * buttons, and placeholder validation before save. Data from PHP:
 * Joomla.getOptions('com_regforms.emailtemplate').
 */
document.addEventListener('DOMContentLoaded', function() {
    const recipientRows = document.getElementById('recipientRows');
    const recipientTextarea = document.getElementById('jform_recipient_fields');
    // Data from the Emailtemplate HtmlView
    const options = Joomla.getOptions('com_regforms.emailtemplate') || {};
    const availableEmailFields = options.emailFields || [];

    // Valid placeholders for validation
    const validSimplePlaceholders = new Set(options.validSimple || []);
    const validBlockPlaceholders = new Set(options.validBlock || []);
    const eachChildCodes = options.eachChildCodes || {};
    // Placeholder syntax: the same patterns EmailService resolves with (Placeholders.php)
    const pattern = (name, extra) => new RegExp(options.patterns[name].source, options.patterns[name].flags + (extra || ''));

    function addRecipientRow(entityType, fieldName) {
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
        Object.keys(grouped).forEach(function(formTitle) {
            const optgroup = document.createElement('optgroup');
            optgroup.label = formTitle;
            grouped[formTitle].forEach(function(ef) {
                const opt = document.createElement('option');
                opt.value = ef.field_code;
                opt.textContent = ef.field_label + ' (' + ef.field_code + ')';
                opt.dataset.entityType = ef.entity_type;
                if (ef.field_code === fieldName) {
                    opt.selected = true;
                }
                optgroup.appendChild(opt);
            });
            selectField.appendChild(optgroup);
        });

        tdField.appendChild(selectField);

        const tdActions = document.createElement('td');
        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'btn btn-sm rf-btn-danger rf-icon-btn';
        removeBtn.title = 'Remove recipient';
        removeBtn.setAttribute('aria-label', 'Remove recipient');
        removeBtn.innerHTML = '<span class="icon-trash" aria-hidden="true"></span>';
        removeBtn.onclick = function() { tr.remove(); };
        tdActions.appendChild(removeBtn);

        tr.appendChild(tdField);
        tr.appendChild(tdActions);
        recipientRows.appendChild(tr);
    }

    document.getElementById('addRecipientBtn').addEventListener('click', function() { addRecipientRow(); });

    // Load existing recipients
    try {
        const existing = recipientTextarea.value.trim();
        if (existing) {
            const recipients = JSON.parse(existing);
            if (Array.isArray(recipients)) {
                recipients.forEach(function(r) {
                    addRecipientRow(r.entity_type || '', r.field_name || '');
                });
            }
        }
    } catch(e) { /* ignore */ }

    // Serialize recipients before submit
    function serializeRecipients() {
        const rows = recipientRows.querySelectorAll('tr');
        const recipients = [];
        rows.forEach(function(row) {
            const selectField = row.querySelector('.recipient-field');
            const field = selectField.value.trim();
            if (field) {
                const selected = selectField.options[selectField.selectedIndex];
                const entityType = selected ? (selected.dataset.entityType || '') : '';
                recipients.push({ entity_type: entityType, field_name: field });
            }
        });
        recipientTextarea.value = JSON.stringify(recipients);
    }

    document.getElementById('adminForm').addEventListener('submit', serializeRecipients);
    RegForms.DirtyForm.addSerializer(serializeRecipients);

    /**
     * Validate all [[placeholder]] tokens in subject and body.
     * Returns array of invalid placeholder strings.
     */
    function validatePlaceholders() {
        const subjectVal = document.getElementById('jform_subject')?.value || '';

        // Get body from TinyMCE if active, else from textarea
        let bodyVal = '';
        if (typeof tinymce !== 'undefined') {
            const mce = tinymce.get('jform_body');
            if (mce && !(typeof mce.isHidden === 'function' && mce.isHidden())) {
                // Use raw HTML so [[brackets]] are preserved (text format can mangle them)
                bodyVal = mce.getContent({ format: 'raw' });
            }
        }
        if (!bodyVal) {
            bodyVal = document.getElementById('jform_body')?.value || '';
        }

        const invalid = [];

        // Validate subject — only simple placeholders allowed (no block placeholders)
        const subjectMatches = subjectVal.matchAll(pattern('any', 'g'));
        for (const m of subjectMatches) {
            const key = m[1].trim();
            if (!validSimplePlaceholders.has(key)) {
                invalid.push('Subject: [[' + key + ']]');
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
                invalid.push('Body: [[#each:' + formCode + ']]');
            }

            // Validate placeholders inside #each — these can use child field codes
            const allowedInEach = new Set(eachChildCodes[formCode] || []);
            const innerMatches = innerContent.matchAll(pattern('simple', 'g'));
            for (const im of innerMatches) {
                const innerKey = im[1].trim();
                if (!allowedInEach.has(innerKey) && !validSimplePlaceholders.has(innerKey)) {
                    invalid.push('Body (inside #each:' + formCode + '): [[' + innerKey + ']]');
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
                    invalid.push('Body: [[' + key + ']]');
                }
                continue;
            }
            // Simple placeholders
            if (!validSimplePlaceholders.has(key)) {
                invalid.push('Body: [[' + key + ']]');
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

        // Validate at least one recipient
        const parsed = JSON.parse(recipientTextarea.value || '[]');
        if (!Array.isArray(parsed) || parsed.length === 0) {
            alert('Please add at least one recipient before saving.');
            return;
        }

        // Validate placeholders in subject and body
        const invalidPlaceholders = validatePlaceholders();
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

    // Track which field was last focused (subject or body)
    let lastFocusedTarget = 'body';
    const subjectField = document.getElementById('jform_subject');
    const bodyTextarea = document.getElementById('jform_body');

    if (subjectField) {
        subjectField.addEventListener('focus', function() {
            lastFocusedTarget = 'subject';
        });
    }

    // Track body focus via the raw textarea (visible when editor is toggled off)
    if (bodyTextarea) {
        bodyTextarea.addEventListener('focus', function() {
            lastFocusedTarget = 'body';
        });
    }

    // Hook into TinyMCE's own event system for reliable focus tracking
    function setupTinyMCEEvents(editor) {
        editor.on('focus click', function() {
            lastFocusedTarget = 'body';
        });
    }

    // Try to attach now, and also listen for future editor init
    if (typeof tinymce !== 'undefined') {
        var mceInstance = tinymce.get('jform_body');
        if (mceInstance) {
            setupTinyMCEEvents(mceInstance);
        }
        tinymce.on('AddEditor', function(e) {
            if (e.editor.id === 'jform_body') {
                e.editor.on('init', function() {
                    setupTinyMCEEvents(e.editor);
                });
            }
        });
    } else {
        // TinyMCE may load after DOMContentLoaded; watch for it
        var tmceCheck = setInterval(function() {
            if (typeof tinymce !== 'undefined') {
                clearInterval(tmceCheck);
                tinymce.on('AddEditor', function(e) {
                    if (e.editor.id === 'jform_body') {
                        e.editor.on('init', function() {
                            setupTinyMCEEvents(e.editor);
                        });
                    }
                });
                var existing = tinymce.get('jform_body');
                if (existing) setupTinyMCEEvents(existing);
            }
        }, 200);
        // Stop checking after 10 seconds
        setTimeout(function() { clearInterval(tmceCheck); }, 10000);
    }

    /**
     * Get the live TinyMCE instance if it exists and is in visual (iframe) mode.
     * Returns null when the editor has been toggled off.
     */
    function getActiveTinyMCE() {
        if (typeof tinymce === 'undefined') return null;
        var mce = tinymce.get('jform_body');
        if (!mce) return null;
        // TinyMCE.isHidden() returns true when the editor is toggled off
        if (typeof mce.isHidden === 'function' && mce.isHidden()) return null;
        return mce;
    }

    // Placeholder insertion — inserts into whichever field was last focused
    function insertIntoTarget(placeholder) {
        if (lastFocusedTarget === 'subject' && subjectField) {
            insertAtCursor(subjectField, placeholder);
            return;
        }

        // Use TinyMCE directly if it's active and visible
        var mce = getActiveTinyMCE();
        if (mce) {
            mce.focus();
            mce.insertContent(placeholder);
            return;
        }

        // Editor is toggled off — insert into the raw textarea
        if (bodyTextarea) {
            insertAtCursor(bodyTextarea, placeholder);
            return;
        }

        // Last resort: insert into subject
        if (subjectField) {
            insertAtCursor(subjectField, placeholder);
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
