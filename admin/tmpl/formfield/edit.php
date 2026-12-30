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
    <?php if ($this->locked) : ?><fieldset class="rf-locked" disabled><?php endif; ?>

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
                <p class="small text-muted regforms-hidden" id="fillFromRequiredNote">Required does not apply: this question is Display only (Fill From an Earlier Form).</p>
            </fieldset>

            <!-- Options editor (for choice fields) -->
            <fieldset class="options-form mt-3 regforms-hidden" id="optionsSection">
                <legend>Options</legend>
                <p class="small text-muted">Each option can have an optional capacity limit. Set to 0 for unlimited.</p>

                <div id="optionsList">
                    <!-- Populated by JS -->
                </div>

                <div class="mt-2 d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-primary" id="addOptionBtn">
                        <span class="icon-plus" aria-hidden="true"></span> Add Option
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" id="sortOptionsBtn" title="Sort options alphabetically">
                        Sort A–Z
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" id="togglePasteBtn" title="Paste options from spreadsheet">
                        <span class="icon-clipboard" aria-hidden="true"></span> Paste from Spreadsheet
                    </button>
                </div>

                <!-- Paste from spreadsheet panel -->
                <div id="pastePanel" class="rf-panel mt-3 p-3 rounded regforms-hidden">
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
                        <button type="button" class="btn btn-sm btn-primary" id="pasteReplaceBtn">
                            <span class="icon-upload" aria-hidden="true"></span> Replace
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="pasteAppendBtn">
                            <span class="icon-plus" aria-hidden="true"></span> Append
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="pasteCancelBtn">Cancel</button>
                    </div>
                </div>

                <!-- Hidden textarea to hold the serialized options for form submission -->
                <textarea name="jform[options]" id="jform_options" class="d-none"><?php echo $this->escape($existingOptions); ?></textarea>
            </fieldset>

            <!-- Multi-column question (MULTI_COLUMN): columns and rows, stored in field_config.table by media/js/multi-column-editor.js -->
            <fieldset class="options-form mt-3 regforms-hidden" id="tableColumnsSection">
                <legend>Columns</legend>
                <p class="small text-muted">
                    The question is a dropdown whose choices are rows of these columns, shown as “first — second — third”.
                    The <strong>key column</strong> identifies the row: its values must be unique, and features that identify
                    a team read it. Each column has a code for email placeholders.
                </p>
                <div id="mcColumns"></div>
                <div class="mt-2 d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-primary" id="mcAddColumn">
                        <span class="icon-plus" aria-hidden="true"></span> Add Column
                    </button>
                </div>
            </fieldset>

            <fieldset class="options-form mt-3 regforms-hidden" id="tableRowsSection">
                <legend>Rows</legend>
                <p class="small text-muted">Each row can have an optional capacity limit: how many entries may choose it. Empty or 0 is unlimited.</p>
                <div class="d-flex gap-2 flex-wrap align-items-center mb-2">
                    <button type="button" class="btn btn-sm btn-primary" id="mcAddRow">
                        <span class="icon-plus" aria-hidden="true"></span> Add Row
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" id="mcTogglePaste" title="Paste rows from a spreadsheet">
                        <span class="icon-clipboard" aria-hidden="true"></span> Paste from Spreadsheet
                    </button>
                    <label for="mcSortColumn" class="small ms-2 mb-0">Sort by</label>
                    <select id="mcSortColumn" class="form-select form-select-sm w-auto"></select>
                    <button type="button" class="btn btn-sm rf-btn" id="mcSort" title="Sort the rows by this column">Sort</button>
                </div>

                <div id="mcPastePanel" class="rf-panel mb-3 p-3 rounded regforms-hidden">
                    <h6>Paste Rows from Spreadsheet</h6>
                    <p class="small text-muted mb-2" id="mcPasteHelp"></p>
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <label for="mcPasteSeparator" class="form-label small">Column separator</label>
                            <select id="mcPasteSeparator" class="form-select form-select-sm">
                                <option value="tab">Tab (copied from a spreadsheet)</option>
                                <option value="comma">Comma</option>
                                <option value="semicolon">Semicolon</option>
                                <option value="pipe">Pipe (|)</option>
                            </select>
                        </div>
                    </div>
                    <textarea id="mcPasteInput" class="form-control mb-2" rows="5"></textarea>
                    <p class="small rf-admin-warning-text regforms-hidden" id="mcPasteError"></p>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-primary" id="mcPasteReplace">
                            <span class="icon-upload" aria-hidden="true"></span> Replace
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="mcPasteAppend">
                            <span class="icon-plus" aria-hidden="true"></span> Append
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="mcPasteCancel">Cancel</button>
                    </div>
                </div>

                <div class="rf-mc-scroll">
                    <table class="table table-sm rf-mc-table" id="mcRowsTable">
                        <thead></thead>
                        <tbody></tbody>
                    </table>
                </div>
                <p class="small text-muted mt-1 mb-0" id="mcRowCount"></p>
                <div id="mcRowProblems" class="small rf-admin-warning-text mt-2 regforms-hidden"></div>
            </fieldset>

            <!-- Number editor (for number fields) -->
            <fieldset class="options-form mt-3 regforms-hidden" id="numberSection">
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
            <fieldset class="options-form mt-3 regforms-hidden" id="gridSection">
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
            <fieldset class="options-form mt-3 regforms-hidden" id="scaleSection">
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
            <fieldset class="options-form mt-3 regforms-hidden" id="mediaSection">
                <legend>Media Configuration</legend>

                <div class="mb-3">
                    <label for="mediaUrl" class="form-label">Media URL</label>
                    <input type="url" id="mediaUrl" class="form-control" placeholder="https://...">
                </div>
            </fieldset>

            <!-- Schedule editor (for schedule fields) -->
            <fieldset class="options-form mt-3 regforms-hidden" id="scheduleSection">
                <legend>Schedule Event Configuration</legend>

                <div class="row mb-3">
                    <div class="col-md-4">
                        <label for="schedEventFullName" class="form-label">Full Event Name</label>
                        <div class="rf-event-select">
                            <select id="schedEventFullName" class="form-select"
                                    data-value="<?php echo $this->escape($existingScheduleConfig['fullName'] ?? ''); ?>"></select>
                        </div>
                        <small class="text-muted">A choice of the Student Events Field set in the form's schedule configuration.</small>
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
                    <label class="form-check-label">
                        <input type="checkbox" id="schedAllowConflicts" class="form-check-input"
                            <?php if (!empty($existingScheduleConfig['allowConflicts'])) echo 'checked'; ?>>
                        Allow conflicts
                    </label>
                    <div><small class="text-muted">A family may pick a time that overlaps a student's block event or another
                        schedule question's pick, after confirming it on submit. The Schedule Solver uses such a time only
                        when the event cannot be placed otherwise.</small></div>
                </div>

                <div class="mb-3">
                    <label for="schedTimePreference" class="form-label">Timeslot Use</label>
                    <select id="schedTimePreference" class="form-select">
                        <option value="">Spread: teams over all the timeslots</option>
                        <option value="cluster"<?php if (($existingScheduleConfig['timePreference'] ?? '') === 'cluster') echo ' selected'; ?>>Cluster: as few timeslots as possible, without gaps</option>
                    </select>
                    <small class="text-muted">How the Schedule Solver fills this event's timeslots. Spread leaves free places all day,
                        so teams can move and the supervisor has fewer teams at a time; Cluster keeps the supervisor's day short.
                        Neither places fewer events, and families can still pick any timeslot.</small>
                </div>

                <!-- Shared timeslots (Phase 13c): media/js/formfield-editor.js fills it from the page options -->
                <div class="mb-3" id="sharedSlotsBlock">
                    <label for="sharedSlotsAdd" class="form-label">Shared Timeslots</label>
                    <p class="small text-muted mb-1">
                        The same event on the self-schedule forms of other root forms, run in the same timeslots: the
                        questions listed here use this question's timeslots, length and Timeslot Use, and a timeslot's capacity
                        counts the teams of all of them together. Saving this question writes its timeslots, length and Timeslot Use to them;
                        each keeps its own name, code and other settings.
                    </p>
                    <div id="sharedSlotsList"></div>
                    <div class="rf-event-select"><select id="sharedSlotsAdd" class="form-select form-select-sm"></select></div>
                    <p class="small text-muted mb-0 regforms-hidden" id="sharedSlotsBlocked"></p>
                </div>

                <div class="mb-3">
                    <label class="form-label">Timeslots</label>
                    <p class="small text-muted mb-1">
                        Capacity is only used for "Single Timeslot Selection" variant. Default capacity is 1; 0 means unlimited.
                    </p>
                    <p class="small mb-1 regforms-hidden" id="sharedSlotsNote"></p>
                    <div id="schedTimeslotList">
                        <?php if (!empty($existingScheduleConfig['timeslots'])) : ?>
                            <?php foreach ($existingScheduleConfig['timeslots'] as $ts) :
                                $tsDay = $ts['day'] ?? '';
                                $tsTime = $ts['startTime'] ?? '';
                                $tsCap = (int) ($ts['capacity'] ?? 1);
                            ?>
                            <div class="timeslot-row rf-dense-row">
                                <input type="time" class="form-control form-control-sm ts-time ts-time-input" value="<?php echo $this->escape($tsTime); ?>">
                                <input type="number" class="form-control form-control-sm ts-capacity ts-capacity-input" placeholder="Capacity" value="<?php echo $tsCap; ?>" min="0">
                                <input type="text" class="form-control form-control-sm ts-day ts-day-input" placeholder="Day (optional)" value="<?php echo $this->escape($tsDay); ?>">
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
                    <div id="schedPastePanel" class="rf-panel mt-2 p-2 rounded regforms-hidden">
                        <p class="small text-muted mb-1">Paste timeslots: columns are Time, Capacity, Day (tab or comma separated). Capacity and Day are optional.</p>
                        <textarea id="schedPasteInput" class="form-control form-control-sm" rows="3" placeholder="09:00&#9;2&#9;Mon"></textarea>
                        <div class="mt-1 d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-primary" id="schedPasteReplaceBtn"><span class="icon-upload" aria-hidden="true"></span> Replace</button>
                            <button type="button" class="btn btn-sm rf-btn" id="schedPasteAppendBtn"><span class="icon-plus" aria-hidden="true"></span> Append</button>
                        </div>
                    </div>
                </div>
            </fieldset>

            <!-- Fill from (#79): media/js/formfield-editor.js fills it from the page options -->
            <fieldset class="options-form mt-3" id="fillFromSection">
                <legend>Fill From an Earlier Form</legend>
                <details id="fillFromDetails" class="regforms-collapsible"<?php echo !empty(($configArr ?? [])['fillFrom']) ? ' open' : ''; ?>>
                    <summary>Fill this question from an earlier form's answer</summary>
                    <p class="small text-muted mt-2 mb-2">
                        Earlier forms are the forms above this one whose entry is always saved before this form opens: those
                        with a linked form on the way down. The question must be of the same type. How: Starting value (an
                        editable copy), Display only (read-only), or Write back (edits the earlier answer).
                    </p>
                    <div class="row g-2">
                        <div class="col-md-7">
                            <label for="fillFromSource" class="form-label">Question</label>
                            <div class="rf-event-select"><select id="fillFromSource" class="form-select"></select></div>
                        </div>
                        <div class="col-md-5">
                            <label for="fillFromMode" class="form-label">How</label>
                            <select id="fillFromMode" class="form-select"></select>
                        </div>
                    </div>
                    <p class="small text-muted mt-2 mb-0" id="fillFromModeHelp"></p>
                    <p class="small rf-admin-warning-text mt-2 mb-0 regforms-hidden" id="fillFromHint"></p>
                    <p class="small rf-admin-warning-text mt-2 mb-0 regforms-hidden" id="fillFromWarning"></p>
                </details>
            </fieldset>

            <!-- Show only when (#6): media/js/formfield-editor.js fills it from the page options -->
            <fieldset class="options-form mt-3" id="showRuleSection">
                <legend>Show Only When</legend>
                <details id="showRuleDetails" class="regforms-collapsible"<?php echo !empty(($configArr ?? [])['showWhen']) ? ' open' : ''; ?>>
                    <summary>Show this question only for some answers</summary>
                    <p class="small text-muted mt-2 mb-2" id="showRuleHelp">
                        The question appears only when a choice question of this form (before or after it), or of a form above
                        it, has the answer you pick. Hidden, it is not required, and an answer it had is removed.
                    </p>
                    <div class="row g-2">
                        <div class="col-md-5">
                            <label for="showRuleSource" class="form-label">Question</label>
                            <div class="rf-event-select"><select id="showRuleSource" class="form-select"></select></div>
                        </div>
                        <div class="col-md-5 regforms-hidden" id="showRuleColumnWrap">
                            <label for="showRuleColumn" class="form-label">Column</label>
                            <div class="rf-event-select"><select id="showRuleColumn" class="form-select"></select></div>
                        </div>
                        <div class="col-md-3">
                            <label for="showRuleOp" class="form-label">Condition</label>
                            <select id="showRuleOp" class="form-select"></select>
                        </div>
                        <div class="col-md-4">
                            <label for="showRuleValue" class="form-label">Choice</label>
                            <div class="rf-event-select"><select id="showRuleValue" class="form-select"></select></div>
                            <small class="text-muted regforms-hidden" id="showRuleValueHint">Ctrl-click (⌘-click on a Mac) to choose several. Shown when exactly these are ticked.</small>
                        </div>
                    </div>
                </details>
            </fieldset>
        </div>

        <!-- Sidebar settings -->
        <div class="col-lg-4">
            <fieldset class="options-form">
                <legend>Advanced</legend>
                <details id="rawConfigDetails" class="regforms-collapsible">
                    <summary>Raw configuration (JSON)</summary>
                    <p class="small text-muted mt-2">Edit the JSON config directly. This is auto-populated from the editors on save.</p>
                    <textarea name="jform[field_config]" id="jform_field_config" class="form-control" rows="8"><?php echo $this->escape($existingConfig); ?></textarea>
                </details>
            </fieldset>
        </div>
    </div>

    <?php if ($this->locked) : ?></fieldset><?php endif; ?>
    <?php echo $this->form->renderField('id'); ?>
    <input type="hidden" name="jform[form_definition_id]" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="form_definition_id" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
