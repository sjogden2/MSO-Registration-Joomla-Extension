<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Joomla\Component\Regforms\Administrator\View\FormField\HtmlView $this */

HTMLHelper::_('behavior.formvalidator');
HTMLHelper::_('behavior.keepalive');

$fieldTypes = $this->fieldTypes;
$currentType = $this->item->field_type ?? 'TEXT';

// Decode existing JSON values for display
$existingOptions = '';
if (!empty($this->item->options)) {
    $decoded = is_string($this->item->options) ? json_decode($this->item->options, true) : $this->item->options;
    if (is_array($decoded)) {
        $existingOptions = implode("\n", $decoded);
    }
}

// Decode existing option limits from field_config
$existingOptionLimits = [];
if (!empty($this->item->field_config)) {
    $configDecoded = is_string($this->item->field_config) ? json_decode($this->item->field_config, true) : $this->item->field_config;
    if (is_array($configDecoded) && isset($configDecoded['optionLimits'])) {
        $existingOptionLimits = $configDecoded['optionLimits'];
    }
}

$existingConfig = '';
$existingScheduleConfig = [];
if (!empty($this->item->field_config)) {
    $decoded = is_string($this->item->field_config) ? $this->item->field_config : json_encode($this->item->field_config, JSON_PRETTY_PRINT);
    $existingConfig = $decoded;
    $configArr = is_string($this->item->field_config) ? json_decode($this->item->field_config, true) : (array) $this->item->field_config;
    if (is_array($configArr) && ($this->item->field_type ?? '') === 'SCHEDULE') {
        $existingScheduleConfig = $configArr;
    }
}
?>

<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) ($this->item->id ?? 0)); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">

    <div class="row">
        <!-- Main field settings -->
        <div class="col-lg-8">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_FORMFIELD_DETAILS'); ?></legend>

                <?php echo $this->form->renderField('field_type'); ?>
                <?php echo $this->form->renderField('label'); ?>
                <?php echo $this->form->renderField('name'); ?>
                <?php echo $this->form->renderField('help_text'); ?>
                <?php echo $this->form->renderField('required'); ?>
            </fieldset>

            <!-- Options editor (for choice fields) -->
            <fieldset class="options-form mt-3" id="optionsSection" style="display:none;">
                <legend>Options</legend>
                <p class="small text-muted">Each option can have an optional capacity limit. Set to 0 for unlimited.</p>

                <div id="optionsList">
                    <!-- Populated by JS -->
                </div>

                <div class="mt-2 d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-primary" onclick="addOptionRow('', 0, true)">
                        <span class="icon-plus" aria-hidden="true"></span> Add Option
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" onclick="sortOptionsAlphabetically()" title="Sort options alphabetically">
                        Sort A–Z
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" onclick="togglePastePanel()" title="Paste options from spreadsheet">
                        <span class="icon-clipboard" aria-hidden="true"></span> Paste from Spreadsheet
                    </button>
                </div>

                <!-- Paste from spreadsheet panel -->
                <div id="pastePanel" class="rf-panel mt-3 p-3 rounded" style="display:none;">
                    <h6>Paste Options from Spreadsheet</h6>
                    <p class="small text-muted mb-2">
                        Paste a list of options. If your data has two columns, the second column will be used as the capacity limit.
                    </p>
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <label for="pasteSeparator" class="form-label small">Separator</label>
                            <select id="pasteSeparator" class="form-select form-select-sm">
                                <option value="auto">Auto-detect</option>
                                <option value="newline">Newline (one per line)</option>
                                <option value="comma">Comma</option>
                                <option value="tab">Tab</option>
                                <option value="semicolon">Semicolon</option>
                                <option value="pipe">Pipe (|)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="pasteColumnSeparator" class="form-label small">Column separator (for limit column)</label>
                            <select id="pasteColumnSeparator" class="form-select form-select-sm">
                                <option value="auto">Auto-detect</option>
                                <option value="tab">Tab</option>
                                <option value="comma">Comma</option>
                                <option value="semicolon">Semicolon</option>
                                <option value="pipe">Pipe (|)</option>
                            </select>
                        </div>
                    </div>
                    <textarea id="pasteInput" class="form-control mb-2" rows="5" placeholder="Paste your options here...&#10;&#10;Examples:&#10;Option A&#10;Option B&#9;10&#10;Option C&#9;5"></textarea>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-primary" onclick="importPastedOptions(false)">
                            <span class="icon-upload" aria-hidden="true"></span> Replace
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" onclick="importPastedOptions(true)">
                            <span class="icon-plus" aria-hidden="true"></span> Append
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" onclick="togglePastePanel()">Cancel</button>
                    </div>
                </div>

                <!-- Hidden textarea to hold the serialized options for form submission -->
                <textarea name="jform[options]" id="jform_options" class="d-none"><?php echo $this->escape($existingOptions); ?></textarea>
            </fieldset>

            <!-- Number editor (for number fields) -->
            <fieldset class="options-form mt-3" id="numberSection" style="display:none;">
                <legend>Number Configuration</legend>

                <div class="row">
                    <div class="col-md-6">
                        <label for="numberMin" class="form-label">Minimum</label>
                        <input type="number" id="numberMin" class="form-control" placeholder="No minimum">
                    </div>
                    <div class="col-md-6">
                        <label for="numberMax" class="form-label">Maximum</label>
                        <input type="number" id="numberMax" class="form-control" placeholder="No maximum">
                    </div>
                </div>
            </fieldset>

            <!-- Grid editor (for grid fields) -->
            <fieldset class="options-form mt-3" id="gridSection" style="display:none;">
                <legend>Grid Configuration</legend>

                <div class="row">
                    <div class="col-md-6">
                        <h5>Row Labels</h5>
                        <p class="small text-muted">One row label per line.</p>
                        <textarea id="gridRows" class="form-control" rows="5" placeholder="Row 1&#10;Row 2&#10;Row 3"></textarea>
                    </div>
                    <div class="col-md-6">
                        <h5>Column Labels</h5>
                        <p class="small text-muted">One column label per line.</p>
                        <textarea id="gridColumns" class="form-control" rows="5" placeholder="Column A&#10;Column B&#10;Column C"></textarea>
                    </div>
                </div>
            </fieldset>

            <!-- Scale editor (for scale/rating fields) -->
            <fieldset class="options-form mt-3" id="scaleSection" style="display:none;">
                <legend>Scale Configuration</legend>

                <div class="row">
                    <div class="col-md-3">
                        <label for="scaleMin" class="form-label">Minimum</label>
                        <input type="number" id="scaleMin" class="form-control" value="1" min="0">
                    </div>
                    <div class="col-md-3">
                        <label for="scaleMax" class="form-label">Maximum</label>
                        <input type="number" id="scaleMax" class="form-control" value="5" min="1">
                    </div>
                    <div class="col-md-3">
                        <label for="scaleLabelLow" class="form-label">Low Label</label>
                        <input type="text" id="scaleLabelLow" class="form-control" placeholder="e.g. Poor">
                    </div>
                    <div class="col-md-3">
                        <label for="scaleLabelHigh" class="form-label">High Label</label>
                        <input type="text" id="scaleLabelHigh" class="form-control" placeholder="e.g. Excellent">
                    </div>
                </div>
            </fieldset>

            <!-- Media editor (for image/video fields) -->
            <fieldset class="options-form mt-3" id="mediaSection" style="display:none;">
                <legend>Media Configuration</legend>

                <div class="mb-3">
                    <label for="mediaUrl" class="form-label">Media URL</label>
                    <input type="url" id="mediaUrl" class="form-control" placeholder="https://...">
                </div>
            </fieldset>

            <!-- Schedule editor (for schedule fields) -->
            <fieldset class="options-form mt-3" id="scheduleSection" style="display:none;">
                <legend>Schedule Event Configuration</legend>

                <div class="row mb-3">
                    <div class="col-md-4">
                        <label for="schedEventFullName" class="form-label">Full Event Name</label>
                        <input type="text" id="schedEventFullName" class="form-control"
                               value="<?php echo $this->escape($existingScheduleConfig['fullName'] ?? ''); ?>"
                               placeholder="e.g. Oral Argument">
                    </div>
                    <div class="col-md-2">
                        <label for="schedEventAbbr" class="form-label">Abbreviation</label>
                        <input type="text" id="schedEventAbbr" class="form-control"
                               value="<?php echo $this->escape($existingScheduleConfig['abbreviation'] ?? ''); ?>"
                               placeholder="e.g. OA">
                    </div>
                    <div class="col-md-3">
                        <label for="schedEventLength" class="form-label">Length (min)</label>
                        <input type="number" id="schedEventLength" class="form-control"
                               value="<?php echo (int) ($existingScheduleConfig['length'] ?? 30); ?>" min="1">
                    </div>
                    <div class="col-md-3">
                        <label for="schedEventPassing" class="form-label">Passing Time (min)</label>
                        <input type="number" id="schedEventPassing" class="form-control"
                               value="<?php echo (int) ($existingScheduleConfig['passingTime'] ?? 10); ?>" min="0">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Timeslots</label>
                    <p class="small text-muted mb-1">
                        Capacity is only used for "Single Timeslot Selection" variant. Default capacity is 1; 0 means unlimited.
                    </p>
                    <div id="schedTimeslotList">
                        <?php if (!empty($existingScheduleConfig['timeslots'])) : ?>
                            <?php foreach ($existingScheduleConfig['timeslots'] as $ts) :
                                $tsDay = $ts['day'] ?? '';
                                $tsTime = $ts['startTime'] ?? '';
                                $tsCap = (int) ($ts['capacity'] ?? 1);
                            ?>
                            <div class="timeslot-row rf-dense-row">
                                <input type="time" class="form-control form-control-sm ts-time" value="<?php echo $this->escape($tsTime); ?>" style="width:140px;">
                                <input type="number" class="form-control form-control-sm ts-capacity" placeholder="Capacity" value="<?php echo $tsCap; ?>" min="0" style="width:100px;">
                                <input type="text" class="form-control form-control-sm ts-day" placeholder="Day (optional)" value="<?php echo $this->escape($tsDay); ?>" style="width:120px;">
                                <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-sched-ts-btn" title="Remove timeslot" aria-label="Remove timeslot"><span class="icon-trash" aria-hidden="true"></span></button>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <div class="mt-1 d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-primary" id="addSchedTimeslotBtn">
                            <span class="icon-plus" aria-hidden="true"></span> Add Timeslot
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="toggleSchedPasteBtn">
                            <span class="icon-clipboard" aria-hidden="true"></span> Paste from Spreadsheet
                        </button>
                    </div>
                    <div id="schedPastePanel" class="rf-panel mt-2 p-2 rounded" style="display:none;">
                        <p class="small text-muted mb-1">Paste timeslots: columns are Time, Capacity, Day (tab or comma separated). Capacity and Day are optional.</p>
                        <textarea id="schedPasteInput" class="form-control form-control-sm" rows="3" placeholder="09:00&#9;2&#9;Mon"></textarea>
                        <div class="mt-1 d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-primary" id="schedPasteReplaceBtn"><span class="icon-upload" aria-hidden="true"></span> Replace</button>
                            <button type="button" class="btn btn-sm rf-btn" id="schedPasteAppendBtn"><span class="icon-plus" aria-hidden="true"></span> Append</button>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>

        <!-- Sidebar settings -->
        <div class="col-lg-4">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_SETTINGS'); ?></legend>
                <?php echo $this->form->renderField('show_in_results'); ?>
            </fieldset>

            <fieldset class="options-form mt-3">
                <legend>Raw Configuration (JSON)</legend>
                <p class="small text-muted">Advanced: edit the JSON config directly. This is auto-populated from the editors above on save.</p>
                <textarea name="jform[field_config]" id="jform_field_config" class="form-control" rows="8"><?php echo $this->escape($existingConfig); ?></textarea>
            </fieldset>
        </div>
    </div>

    <?php echo $this->form->renderField('id'); ?>
    <input type="hidden" name="jform[form_definition_id]" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="form_definition_id" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>

<script>
document.addEventListener('DOMContentLoaded', function() {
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

    // Existing option limits from PHP
    const existingOptionLimits = <?php echo json_encode($existingOptionLimits, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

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
    const scaleTypes = ['SCALE', 'RATING'];
    const mediaTypes = ['IMAGE', 'VIDEO'];
    const scheduleTypes = ['SCHEDULE'];

    function showTypeEditors(type) {
        optionsSection.style.display = choiceTypes.includes(type) ? '' : 'none';
        numberSection.style.display = numberTypes.includes(type) ? '' : 'none';
        gridSection.style.display = gridTypes.includes(type) ? '' : 'none';
        scaleSection.style.display = scaleTypes.includes(type) ? '' : 'none';
        mediaSection.style.display = mediaTypes.includes(type) ? '' : 'none';
        scheduleSection.style.display = scheduleTypes.includes(type) ? '' : 'none';
    }

    fieldTypeSelect.addEventListener('change', function() {
        showTypeEditors(this.value);
    });

    showTypeEditors(fieldTypeSelect.value);

    // --- Options editor with drag-and-drop reordering ---
    let draggedOption = null;

    // focus: only when the admin clicks Add Option (not when loading or pasting options)
    window.addOptionRow = function(value, limit, focus = false) {
        const row = document.createElement('div');
        row.className = 'option-row rf-dense-row';
        row.draggable = true;

        const handle = document.createElement('span');
        handle.className = 'drag-handle';
        handle.title = 'Drag to reorder';
        handle.innerHTML = '&#x2630;';

        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'form-control form-control-sm option-input';
        input.value = value || '';
        input.placeholder = 'Option text';

        const limitInput = document.createElement('input');
        limitInput.type = 'number';
        limitInput.className = 'form-control form-control-sm option-limit';
        limitInput.value = (limit !== undefined && limit !== null) ? limit : 0;
        limitInput.min = 0;
        limitInput.placeholder = '0';
        limitInput.title = 'Capacity limit (0 = unlimited)';
        limitInput.style.cssText = 'width:90px;flex:0 0 90px;';

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'btn btn-sm rf-btn-danger rf-icon-btn';
        removeBtn.title = 'Remove option';
        removeBtn.setAttribute('aria-label', 'Remove option');
        removeBtn.innerHTML = '<span class="icon-trash" aria-hidden="true"></span>';
        removeBtn.onclick = function() { row.remove(); };

        row.appendChild(handle);
        row.appendChild(input);
        row.appendChild(limitInput);
        row.appendChild(removeBtn);

        row.addEventListener('dragstart', function(e) {
            draggedOption = row;
            row.style.opacity = '0.5';
            e.dataTransfer.effectAllowed = 'move';
        });
        row.addEventListener('dragend', function() {
            row.style.opacity = '1';
            draggedOption = null;
        });

        optionsList.appendChild(row);
        if (focus) input.focus();
    };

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

    window.sortOptionsAlphabetically = function() {
        const rows = Array.from(optionsList.querySelectorAll('.option-row'));
        rows.sort(function(a, b) {
            const va = a.querySelector('.option-input').value.toLowerCase();
            const vb = b.querySelector('.option-input').value.toLowerCase();
            return va.localeCompare(vb, undefined, { numeric: true, sensitivity: 'base' });
        });
        rows.forEach(function(row) { optionsList.appendChild(row); });
    };

    // --- Paste from spreadsheet ---
    window.togglePastePanel = function() {
        const panel = document.getElementById('pastePanel');
        panel.style.display = panel.style.display === 'none' ? '' : 'none';
    };

    window.importPastedOptions = function(append) {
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
        document.getElementById('pastePanel').style.display = 'none';
    };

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

    function serializeEditors() {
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

            const timeslots = [];
            document.querySelectorAll('#schedTimeslotList .timeslot-row').forEach(function(row) {
                const day = row.querySelector('.ts-day')?.value?.trim() || '';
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
    function createSchedTimeslotRow(day, time, capacity) {
        const row = document.createElement('div');
        row.className = 'timeslot-row rf-dense-row';
        row.innerHTML = `
            <input type="time" class="form-control form-control-sm ts-time" style="width:140px;">
            <input type="number" class="form-control form-control-sm ts-capacity" placeholder="Capacity" min="0" style="width:100px;">
            <input type="text" class="form-control form-control-sm ts-day" placeholder="Day (optional)" style="width:120px;">
            <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-sched-ts-btn" title="Remove timeslot" aria-label="Remove timeslot"><span class="icon-trash" aria-hidden="true"></span></button>`;
        // Values set as properties (not interpolated into HTML) so pasted text cannot inject markup
        row.querySelector('.ts-time').value = time || '';
        const cap = parseInt(capacity, 10);
        row.querySelector('.ts-capacity').value = Number.isNaN(cap) || cap < 0 ? 1 : cap;
        row.querySelector('.ts-day').value = day || '';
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
            const day = (cols[2] || '').trim();
            list.appendChild(createSchedTimeslotRow(day, time, capacity));
        });

        document.getElementById('schedPastePanel').style.display = 'none';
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
            var panel = document.getElementById('schedPastePanel');
            panel.style.display = panel.style.display === 'none' ? '' : 'none';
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
</script>
