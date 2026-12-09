<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Joomla\Component\Regforms\Administrator\View\EmailTemplate\HtmlView $this */

HTMLHelper::_('behavior.formvalidator');
HTMLHelper::_('behavior.keepalive');

$placeholders = $this->placeholders;
$emailFields = $this->emailFields ?? [];

// Decode existing recipient fields for display
$existingRecipients = '';
if (!empty($this->item->recipient_fields)) {
    $decoded = is_string($this->item->recipient_fields) ? $this->item->recipient_fields : json_encode($this->item->recipient_fields, JSON_PRETTY_PRINT);
    $existingRecipients = $decoded;
}
?>

<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) ($this->item->id ?? 0)); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">

    <div class="row">
        <div class="col-lg-8">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_EMAILTEMPLATE_DETAILS'); ?></legend>

                <?php echo $this->form->renderField('event'); ?>
                <?php echo $this->form->renderField('subject'); ?>
                <?php echo $this->form->renderField('body'); ?>
                <?php echo $this->form->renderField('enabled'); ?>
            </fieldset>

            <fieldset class="options-form mt-3">
                <legend>Recipients</legend>
                <p class="small text-muted">
                    Select which email/phone fields should receive this email.
                </p>

                <div class="mb-3" id="recipientEditor">
                    <table class="table table-sm rf-dense-table" id="recipientTable">
                        <thead>
                            <tr>
                                <th>Field</th>
                                <th style="width:80px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="recipientRows">
                            <!-- Populated by JS -->
                        </tbody>
                    </table>
                    <button type="button" class="btn btn-sm btn-primary" onclick="addRecipientRow()">
                        <span class="icon-plus" aria-hidden="true"></span> Add Recipient
                    </button>
                </div>

                <!-- Hidden field for serialized JSON -->
                <textarea name="jform[recipient_fields]" id="jform_recipient_fields" class="d-none"><?php echo $this->escape($existingRecipients); ?></textarea>
            </fieldset>
        </div>

        <div class="col-lg-4">
            <fieldset class="options-form">
                <legend>Available Placeholders</legend>
                <p class="small text-muted">Click to insert into subject or body. Block placeholders cannot be used in the subject line.</p>
            </fieldset>

            <?php if (!empty($placeholders['own'])) : ?>
                <fieldset class="options-form mt-2">
                    <legend>This Form: <?php echo $this->escape($placeholders['ownTitle']); ?></legend>
                    <div class="mb-2">
                        <?php foreach ($placeholders['own'] as $field) : ?>
                            <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                    data-placeholder="[[<?php echo $this->escape($field->name); ?>]]"
                                    title="<?php echo $this->escape($field->label); ?>">
                                <?php echo $this->escape($field->name); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <h6 class="mt-2">Block Placeholders</h6>
                    <div class="mb-2">
                        <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                data-placeholder="[[#list:<?php echo $this->escape($placeholders['ownCode']); ?>]]"
                                title="Generates a list of all field values for this form (<?php echo $this->escape($placeholders['ownTitle']); ?>)">
                            #list:<?php echo $this->escape($placeholders['ownCode']); ?>
                        </button>
                        <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                data-placeholder="[[editURL]]"
                                title="Link for the submitter to edit their response">
                            editURL
                        </button>
                        <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                data-placeholder="[[baseURL]]"
                                title="Registration page URL">
                            baseURL
                        </button>
                        <?php
                        $linkedChildren = array_filter($placeholders['children'] ?? [], fn($c) => $c['relationshipType'] === 'linked');
                        foreach ($linkedChildren as $child) : ?>
                            <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                    data-placeholder="[[#linkedFormURL:<?php echo $this->escape($child['code']); ?>]]"
                                    title="Generates a URL for the linked form '<?php echo $this->escape($child['title']); ?>'">
                                #linkedFormURL:<?php echo $this->escape($child['code']); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            <?php endif; ?>

            <?php foreach ($placeholders['parents'] ?? [] as $parentIdx => $parentForm) : ?>
                <fieldset class="options-form mt-2">
                    <legend>
                        <?php echo $parentIdx === 0 ? 'Parent' : 'Ancestor'; ?>
                        <span class="badge rf-chip rf-tag"><?php echo $this->escape($parentForm['code']); ?></span>
                        <?php echo $this->escape($parentForm['title']); ?>
                    </legend>
                    <?php if (!empty($parentForm['fields'])) : ?>
                        <div class="mb-2">
                            <?php foreach ($parentForm['fields'] as $field) : ?>
                                <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                        data-placeholder="[[<?php echo $this->escape($parentForm['code'] . ':' . $field->name); ?>]]"
                                        title="<?php echo $this->escape($field->label); ?> (from <?php echo $this->escape($parentForm['title']); ?>)">
                                    <?php echo $this->escape($parentForm['code'] . ':' . $field->name); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <h6 class="mt-2">Block Placeholders</h6>
                    <div class="mb-2">
                        <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                data-placeholder="[[#list:<?php echo $this->escape($parentForm['code']); ?>]]"
                                title="Generates a list of all field values for <?php echo $this->escape($parentForm['title']); ?>">
                            #list:<?php echo $this->escape($parentForm['code']); ?>
                        </button>
                    </div>
                </fieldset>
            <?php endforeach; ?>

            <?php
            $subformChildren = array_filter($placeholders['children'] ?? [], fn($c) => $c['relationshipType'] === 'sub_form');
            foreach ($subformChildren as $child) : ?>
                <fieldset class="options-form mt-2">
                    <legend>Child: <?php echo $this->escape($child['title']); ?>
                        <span class="badge rf-chip rf-tag">
                            <?php echo $child['relationshipType'] === 'sub_form' ? 'Sub-form' : 'Linked'; ?>
                        </span>
                    </legend>
                    <?php if (!empty($child['fields'])) : ?>
                        <h6>Block Placeholders</h6>
                        <div class="mb-2">
                            <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                    data-placeholder="[[#table:<?php echo $this->escape($child['code']); ?>]]"
                                    title="Auto-generates an HTML table of all entries for '<?php echo $this->escape($child['title']); ?>'">
                                #table:<?php echo $this->escape($child['code']); ?>
                            </button>
                            <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                    data-placeholder="[[#each:<?php echo $this->escape($child['code']); ?>]]&#10;&#10;[[/each]]"
                                    title="Iterate over entries for '<?php echo $this->escape($child['title']); ?>'">
                                #each:<?php echo $this->escape($child['code']); ?>
                            </button>
                        </div>
                        <div class="mb-2">
                            <?php if ($child['relationshipType'] === 'sub_form') : ?>
                                <span class="small text-muted">Fields (use inside #each block):</span><br>
                            <?php endif; ?>
                            <?php foreach ($child['fields'] as $field) : ?>
                                <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                        data-placeholder="[[<?php echo $this->escape($field->name); ?>]]"
                                        title="<?php echo $this->escape($field->label); ?>">
                                    <?php echo $this->escape($field->name); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </fieldset>
            <?php endforeach; ?>

            <fieldset class="options-form mt-3">
                <legend>Event Types</legend>
                <dl class="small">
                    <dt>On Submit</dt>
                    <dd class="text-muted">Sent when this form is first submitted.</dd>
                    <dt>On Edit</dt>
                    <dd class="text-muted">Sent when an existing submission is edited.</dd>
                </dl>
            </fieldset>
        </div>
    </div>

    <?php echo $this->form->renderField('id'); ?>
    <input type="hidden" name="jform[form_definition_id]" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="form_definition_id" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>

<?php
// Build set of all valid placeholders for JS validation
$validSimple = ['baseURL', 'editURL'];
$validBlock = [];
$eachChildCodes = []; // field codes valid inside #each blocks, keyed by form code

// Own form fields
foreach ($placeholders['own'] as $field) {
    $validSimple[] = $field->name;
    // Also valid with explicit form-code prefix
    if (!empty($placeholders['ownCode'])) {
        $validSimple[] = $placeholders['ownCode'] . ':' . $field->name;
    }
}
$validBlock[] = '#list:' . ($placeholders['ownCode'] ?? '');

// Parent chain fields (both bare and form-code:field-code)
foreach ($placeholders['parents'] ?? [] as $parentForm) {
    foreach ($parentForm['fields'] as $field) {
        $validSimple[] = $field->name;
        $validSimple[] = $parentForm['code'] . ':' . $field->name;
    }
    $validBlock[] = '#list:' . $parentForm['code'];
}

// Child form placeholders
foreach ($placeholders['children'] ?? [] as $child) {
    if ($child['relationshipType'] === 'linked') {
        $validBlock[] = '#linkedFormURL:' . $child['code'];
    }
    if ($child['relationshipType'] === 'sub_form') {
        $validBlock[] = '#table:' . $child['code'];
        $validBlock[] = '#each:' . $child['code'];
        $childFieldCodes = [];
        foreach ($child['fields'] as $field) {
            $childFieldCodes[] = $field->name;
        }
        $eachChildCodes[$child['code']] = $childFieldCodes;
    }
}
?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const recipientRows = document.getElementById('recipientRows');
    const recipientTextarea = document.getElementById('jform_recipient_fields');
    const availableEmailFields = <?php echo json_encode($emailFields, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    // Valid placeholders for validation
    const validSimplePlaceholders = new Set(<?php echo json_encode(array_values(array_unique($validSimple)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
    const validBlockPlaceholders = new Set(<?php echo json_encode(array_values(array_unique($validBlock)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
    const eachChildCodes = <?php echo json_encode($eachChildCodes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    window.addRecipientRow = function(entityType, fieldName) {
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
    };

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
        const subjectMatches = subjectVal.matchAll(/\[\[([^\]]+?)\]\]/g);
        for (const m of subjectMatches) {
            const key = m[1].trim();
            if (!validSimplePlaceholders.has(key)) {
                invalid.push('Subject: [[' + key + ']]');
            }
        }

        // Validate body — handle #each blocks specially, then validate remaining
        // First, extract and validate content inside #each blocks
        const eachBlockRegex = /\[\[#each:(.+?)\]\]([\s\S]*?)\[\[\/each\]\]/g;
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
            const innerMatches = innerContent.matchAll(/\[\[([^#\/][^\]]*?)\]\]/g);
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
        const bodyMatches = bodyOutside.matchAll(/\[\[([^\]]+?)\]\]/g);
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

    // Each placeholder button gets a copy button beside it (clicking the placeholder itself inserts it)
    document.querySelectorAll('.placeholder-btn').forEach(function(btn) {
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
</script>
