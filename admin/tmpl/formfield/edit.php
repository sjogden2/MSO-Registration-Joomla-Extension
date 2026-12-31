<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Regforms\Administrator\Model\FormfieldModel;

/** @var \Joomla\Component\Regforms\Administrator\View\FormField\HtmlView $this */

HTMLHelper::_('behavior.formvalidator');
HTMLHelper::_('behavior.keepalive');

$e = fn ($s) => $this->escape((string) $s);
$currentType = $this->item->field_type ?? 'TEXT';

// Stored options as one per line (media/js/formfield-editor.js builds the rows from them)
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
    $existingConfig = is_string($this->item->field_config) ? $this->item->field_config : json_encode($this->item->field_config);
    $configArr = json_decode($existingConfig, true);
    if (is_array($configArr) && $currentType === 'SCHEDULE') {
        $existingScheduleConfig = $configArr;
    }
}

// P15: one Schedule timeslot row (a stored day is kept, not shown); also the template for new rows
$timeslotRow = function (array $ts = []) use ($e) {
    $cap = (int) ($ts['capacity'] ?? 1);
    ob_start(); ?>
    <div class="timeslot-row rf-dense-row" data-day="<?php echo $e($ts['day'] ?? ''); ?>">
        <input type="time" class="form-control form-control-sm ts-time ts-time-input" aria-label="<?php echo Text::_('COM_REGFORMS_FD_TS_TIME'); ?>" value="<?php echo $e($ts['startTime'] ?? ''); ?>">
        <input type="number" class="form-control form-control-sm ts-capacity ts-capacity-input" aria-label="<?php echo Text::_('COM_REGFORMS_Q_TS_CAPACITY'); ?>" placeholder="<?php echo Text::_('COM_REGFORMS_Q_TS_CAPACITY'); ?>" value="<?php echo $cap < 0 ? 1 : $cap; ?>" min="0">
        <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-sched-ts-btn" title="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_TIMESLOT'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_TIMESLOT'); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
    </div>
    <?php return ob_get_clean();
};
// Required does not apply to a type with nothing to answer (P22)
$noAnswer = in_array($currentType, FormfieldModel::NO_ANSWER_TYPES, true);
?>

<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) ($this->item->id ?? 0)); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">
    <?php if ($this->locked) : ?><fieldset class="rf-locked" disabled><?php endif; ?>

    <!-- N24: the question and its type's editors in the main column; Advanced settings beside them, last on a phone -->
    <div class="row">
        <div class="col-lg-8">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_SECTION_QUESTION'); ?></legend>
                <?php echo $this->form->renderField('field_type'); ?>
                <?php echo $this->form->renderField('label'); ?>
                <?php echo $this->form->renderField('help_text'); ?>
                <div id="requiredGroup"<?php if ($noAnswer) echo ' class="regforms-hidden"'; ?>>
                    <?php echo $this->form->renderField('required'); ?>
                </div>
                <p class="small text-muted regforms-hidden" id="fillFromRequiredNote"><?php echo Text::_('COM_REGFORMS_Q_REQUIRED_DISPLAY_ONLY'); ?></p>
            </fieldset>

            <!-- Options editor (for choice fields) -->
            <fieldset class="options-form mt-3 regforms-hidden" id="optionsSection">
                <legend><?php echo Text::_('COM_REGFORMS_Q_OPTIONS'); ?></legend>
                <p class="small text-muted"><?php echo Text::_('COM_REGFORMS_Q_OPTIONS_DESC'); ?></p>

                <div id="optionsList"></div>

                <div class="mt-2 d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-primary" id="addOptionBtn">
                        <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_Q_ADD_OPTION'); ?>
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" id="sortOptionsBtn" title="<?php echo Text::_('COM_REGFORMS_Q_SORT_TITLE'); ?>">
                        <?php echo Text::_('COM_REGFORMS_Q_SORT'); ?>
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" id="togglePasteBtn" title="<?php echo Text::_('COM_REGFORMS_Q_PASTE_OPTIONS_TITLE'); ?>">
                        <span class="icon-clipboard" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE'); ?>
                    </button>
                </div>

                <div id="pastePanel" class="rf-panel mt-3 p-3 rounded regforms-hidden">
                    <h6><?php echo Text::_('COM_REGFORMS_Q_PASTE_OPTIONS'); ?></h6>
                    <p class="small text-muted mb-2"><?php echo Text::_('COM_REGFORMS_Q_PASTE_OPTIONS_DESC'); ?></p>
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <label for="pasteSeparator" class="form-label small"><?php echo Text::_('COM_REGFORMS_Q_PASTE_SEPARATOR'); ?></label>
                            <select id="pasteSeparator" class="form-select form-select-sm">
                                <option value="auto"><?php echo Text::_('COM_REGFORMS_Q_SEP_AUTO'); ?></option>
                                <option value="newline"><?php echo Text::_('COM_REGFORMS_Q_SEP_NEWLINE'); ?></option>
                                <option value="comma"><?php echo Text::_('COM_REGFORMS_Q_SEP_COMMA'); ?></option>
                                <option value="tab"><?php echo Text::_('COM_REGFORMS_Q_SEP_TAB'); ?></option>
                                <option value="semicolon"><?php echo Text::_('COM_REGFORMS_Q_SEP_SEMICOLON'); ?></option>
                                <option value="pipe"><?php echo Text::_('COM_REGFORMS_Q_SEP_PIPE'); ?></option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="pasteColumnSeparator" class="form-label small"><?php echo Text::_('COM_REGFORMS_Q_PASTE_COLUMN_SEPARATOR'); ?></label>
                            <select id="pasteColumnSeparator" class="form-select form-select-sm">
                                <option value="auto"><?php echo Text::_('COM_REGFORMS_Q_SEP_AUTO'); ?></option>
                                <option value="tab"><?php echo Text::_('COM_REGFORMS_Q_SEP_TAB'); ?></option>
                                <option value="comma"><?php echo Text::_('COM_REGFORMS_Q_SEP_COMMA'); ?></option>
                                <option value="semicolon"><?php echo Text::_('COM_REGFORMS_Q_SEP_SEMICOLON'); ?></option>
                                <option value="pipe"><?php echo Text::_('COM_REGFORMS_Q_SEP_PIPE'); ?></option>
                            </select>
                        </div>
                    </div>
                    <textarea id="pasteInput" class="form-control mb-2" rows="5" aria-label="<?php echo Text::_('COM_REGFORMS_Q_PASTE_OPTIONS_LABEL'); ?>" placeholder="<?php echo $this->escape(str_replace('|', "\n", Text::_('COM_REGFORMS_Q_PASTE_EXAMPLE'))); ?>"></textarea>
                    <p class="small rf-admin-warning-text regforms-hidden" id="pasteReplaceWarning"></p>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-primary" id="pasteReplaceBtn">
                            <span class="icon-upload" aria-hidden="true"></span> <span class="rf-btn-text"><?php echo Text::_('COM_REGFORMS_FD_PASTE_REPLACE'); ?></span>
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="pasteAppendBtn">
                            <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE_APPEND'); ?>
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="pasteCancelBtn"><?php echo Text::_('JCANCEL'); ?></button>
                    </div>
                </div>

                <textarea name="jform[options]" id="jform_options" class="d-none"><?php echo $e($existingOptions); ?></textarea>
            </fieldset>

            <!-- Multi-column question (MULTI_COLUMN): columns and rows, stored in field_config.table by media/js/multi-column-editor.js -->
            <fieldset class="options-form mt-3 regforms-hidden" id="tableColumnsSection">
                <legend><?php echo Text::_('COM_REGFORMS_Q_COLUMNS'); ?></legend>
                <p class="small text-muted"><?php echo Text::_('COM_REGFORMS_Q_COLUMNS_DESC'); ?></p>
                <div id="mcColumns"></div>
                <div class="mt-2 d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-primary" id="mcAddColumn">
                        <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_Q_ADD_COLUMN'); ?>
                    </button>
                </div>
            </fieldset>

            <fieldset class="options-form mt-3 regforms-hidden" id="tableRowsSection">
                <legend><?php echo Text::_('COM_REGFORMS_Q_ROWS'); ?></legend>
                <p class="small text-muted"><?php echo Text::_('COM_REGFORMS_Q_ROWS_DESC'); ?></p>
                <div class="d-flex gap-2 flex-wrap align-items-center mb-2">
                    <button type="button" class="btn btn-sm btn-primary" id="mcAddRow">
                        <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_Q_ADD_ROW'); ?>
                    </button>
                    <button type="button" class="btn btn-sm rf-btn" id="mcTogglePaste" title="<?php echo Text::_('COM_REGFORMS_Q_PASTE_ROWS_TITLE'); ?>">
                        <span class="icon-clipboard" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE'); ?>
                    </button>
                    <label for="mcSortColumn" class="small ms-2 mb-0"><?php echo Text::_('COM_REGFORMS_Q_SORT_BY'); ?></label>
                    <select id="mcSortColumn" class="form-select form-select-sm w-auto"></select>
                    <button type="button" class="btn btn-sm rf-btn" id="mcSort" title="<?php echo Text::_('COM_REGFORMS_Q_SORT_ROWS_TITLE'); ?>"><?php echo Text::_('COM_REGFORMS_Q_SORT_ROWS'); ?></button>
                </div>

                <div id="mcPastePanel" class="rf-panel mb-3 p-3 rounded regforms-hidden">
                    <h6><?php echo Text::_('COM_REGFORMS_Q_PASTE_ROWS'); ?></h6>
                    <p class="small text-muted mb-2" id="mcPasteHelp"></p>
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <label for="mcPasteSeparator" class="form-label small"><?php echo Text::_('COM_REGFORMS_Q_PASTE_COLUMN_SEPARATOR_ROWS'); ?></label>
                            <select id="mcPasteSeparator" class="form-select form-select-sm">
                                <option value="tab"><?php echo Text::_('COM_REGFORMS_Q_SEP_TAB_SHEET'); ?></option>
                                <option value="comma"><?php echo Text::_('COM_REGFORMS_Q_SEP_COMMA'); ?></option>
                                <option value="semicolon"><?php echo Text::_('COM_REGFORMS_Q_SEP_SEMICOLON'); ?></option>
                                <option value="pipe"><?php echo Text::_('COM_REGFORMS_Q_SEP_PIPE'); ?></option>
                            </select>
                        </div>
                    </div>
                    <textarea id="mcPasteInput" class="form-control mb-2" rows="5" aria-label="<?php echo Text::_('COM_REGFORMS_Q_PASTE_ROWS_LABEL'); ?>"></textarea>
                    <p class="small rf-admin-warning-text regforms-hidden" id="mcPasteError"></p>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-primary" id="mcPasteReplace">
                            <span class="icon-upload" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE_REPLACE'); ?>
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="mcPasteAppend">
                            <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE_APPEND'); ?>
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="mcPasteCancel"><?php echo Text::_('JCANCEL'); ?></button>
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

            <!-- Number editor -->
            <fieldset class="options-form mt-3 regforms-hidden" id="numberSection">
                <legend><?php echo Text::_('COM_REGFORMS_Q_NUMBER'); ?></legend>
                <div class="row">
                    <div class="col-md-6">
                        <label for="numberMin" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_MIN'); ?></label>
                        <input type="number" id="numberMin" class="form-control" placeholder="<?php echo Text::_('COM_REGFORMS_Q_NO_MIN'); ?>">
                    </div>
                    <div class="col-md-6">
                        <label for="numberMax" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_MAX'); ?></label>
                        <input type="number" id="numberMax" class="form-control" placeholder="<?php echo Text::_('COM_REGFORMS_Q_NO_MAX'); ?>">
                    </div>
                </div>
            </fieldset>

            <!-- Grid editor (P24: labelled) -->
            <fieldset class="options-form mt-3 regforms-hidden" id="gridSection">
                <legend><?php echo Text::_('COM_REGFORMS_Q_GRID'); ?></legend>
                <div class="row">
                    <div class="col-md-6">
                        <label for="gridRows" class="form-label fw-bold"><?php echo Text::_('COM_REGFORMS_Q_GRID_ROWS'); ?></label>
                        <textarea id="gridRows" class="form-control" rows="5" aria-describedby="gridRowsHelp" placeholder="<?php echo $this->escape(str_replace('|', "\n", Text::_('COM_REGFORMS_Q_GRID_ROWS_EXAMPLE'))); ?>"></textarea>
                        <small class="text-muted" id="gridRowsHelp"><?php echo Text::_('COM_REGFORMS_Q_GRID_ROWS_DESC'); ?></small>
                    </div>
                    <div class="col-md-6">
                        <label for="gridColumns" class="form-label fw-bold"><?php echo Text::_('COM_REGFORMS_Q_GRID_COLUMNS'); ?></label>
                        <textarea id="gridColumns" class="form-control" rows="5" aria-describedby="gridColumnsHelp" placeholder="<?php echo $this->escape(str_replace('|', "\n", Text::_('COM_REGFORMS_Q_GRID_COLUMNS_EXAMPLE'))); ?>"></textarea>
                        <small class="text-muted" id="gridColumnsHelp"><?php echo Text::_('COM_REGFORMS_Q_GRID_COLUMNS_DESC'); ?></small>
                    </div>
                </div>
            </fieldset>

            <!-- Scale editor -->
            <fieldset class="options-form mt-3 regforms-hidden" id="scaleSection">
                <legend><?php echo Text::_('COM_REGFORMS_Q_SCALE'); ?></legend>
                <div class="row">
                    <div class="col-6 col-md-3">
                        <label for="scaleMin" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_MIN'); ?></label>
                        <input type="number" id="scaleMin" class="form-control" value="1" min="0">
                    </div>
                    <div class="col-6 col-md-3">
                        <label for="scaleMax" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_MAX'); ?></label>
                        <input type="number" id="scaleMax" class="form-control" value="5" min="1">
                    </div>
                    <div class="col-6 col-md-3">
                        <label for="scaleLabelLow" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_SCALE_LOW'); ?></label>
                        <input type="text" id="scaleLabelLow" class="form-control" placeholder="<?php echo Text::_('COM_REGFORMS_Q_SCALE_LOW_HINT'); ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <label for="scaleLabelHigh" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_SCALE_HIGH'); ?></label>
                        <input type="text" id="scaleLabelHigh" class="form-control" placeholder="<?php echo Text::_('COM_REGFORMS_Q_SCALE_HIGH_HINT'); ?>">
                    </div>
                </div>
            </fieldset>

            <!-- Media editor -->
            <fieldset class="options-form mt-3 regforms-hidden" id="mediaSection">
                <legend><?php echo Text::_('COM_REGFORMS_Q_MEDIA'); ?></legend>
                <div class="mb-3">
                    <label for="mediaUrl" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_MEDIA_URL'); ?></label>
                    <input type="url" id="mediaUrl" class="form-control" placeholder="https://...">
                </div>
            </fieldset>

            <!-- Schedule editor -->
            <fieldset class="options-form mt-3 regforms-hidden" id="scheduleSection">
                <legend><?php echo Text::_('COM_REGFORMS_Q_SCHEDULE'); ?></legend>

                <div class="row mb-3">
                    <div class="col-md-4">
                        <label for="schedEventFullName" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_SCHED_FULL_NAME'); ?></label>
                        <div class="rf-event-select">
                            <select id="schedEventFullName" class="form-select" aria-describedby="schedEventFullNameHelp"
                                    data-value="<?php echo $e($existingScheduleConfig['fullName'] ?? ''); ?>"></select>
                        </div>
                        <small class="text-muted" id="schedEventFullNameHelp"><?php echo Text::_('COM_REGFORMS_Q_SCHED_FULL_NAME_DESC'); ?></small>
                    </div>
                    <div class="col-6 col-md-2">
                        <label for="schedEventAbbr" class="form-label"><?php echo Text::_('COM_REGFORMS_FD_BE_ABBR'); ?></label>
                        <input type="text" id="schedEventAbbr" class="form-control" value="<?php echo $e($existingScheduleConfig['abbreviation'] ?? ''); ?>" placeholder="<?php echo Text::_('COM_REGFORMS_Q_SCHED_ABBR_HINT'); ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <label for="schedEventLength" class="form-label"><?php echo Text::_('COM_REGFORMS_FD_BE_LENGTH'); ?></label>
                        <input type="number" id="schedEventLength" class="form-control" value="<?php echo (int) ($existingScheduleConfig['length'] ?? 30); ?>" min="1">
                    </div>
                    <div class="col-6 col-md-3">
                        <label for="schedEventPassing" class="form-label"><?php echo Text::_('COM_REGFORMS_FD_BE_PASSING'); ?></label>
                        <input type="number" id="schedEventPassing" class="form-control" value="<?php echo (int) ($existingScheduleConfig['passingTime'] ?? 10); ?>" min="0">
                    </div>
                </div>

                <div class="mb-3 form-check">
                    <input type="checkbox" id="schedAllowConflicts" class="form-check-input" aria-describedby="schedAllowConflictsHelp"<?php if (!empty($existingScheduleConfig['allowConflicts'])) echo ' checked'; ?>>
                    <label class="form-check-label" for="schedAllowConflicts"><?php echo Text::_('COM_REGFORMS_Q_SCHED_CONFLICTS'); ?></label>
                    <div><small class="text-muted" id="schedAllowConflictsHelp"><?php echo Text::_('COM_REGFORMS_Q_SCHED_CONFLICTS_DESC'); ?></small></div>
                </div>

                <div class="mb-3">
                    <label for="schedTimePreference" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_SCHED_USE'); ?></label>
                    <select id="schedTimePreference" class="form-select" aria-describedby="schedTimePreferenceHelp">
                        <option value=""><?php echo Text::_('COM_REGFORMS_Q_SCHED_USE_SPREAD'); ?></option>
                        <option value="cluster"<?php if (($existingScheduleConfig['timePreference'] ?? '') === 'cluster') echo ' selected'; ?>><?php echo Text::_('COM_REGFORMS_Q_SCHED_USE_CLUSTER'); ?></option>
                    </select>
                    <small class="text-muted" id="schedTimePreferenceHelp"><?php echo Text::_('COM_REGFORMS_Q_SCHED_USE_DESC'); ?></small>
                </div>

                <!-- Shared timeslots (Phase 13c): media/js/formfield-editor.js fills it from the page options -->
                <div class="mb-3" id="sharedSlotsBlock">
                    <label for="sharedSlotsAdd" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_SHARED'); ?></label>
                    <p class="small text-muted mb-1"><?php echo Text::_('COM_REGFORMS_Q_SHARED_DESC'); ?></p>
                    <div id="sharedSlotsList"></div>
                    <div class="rf-event-select"><select id="sharedSlotsAdd" class="form-select form-select-sm"></select></div>
                    <p class="small text-muted mb-0 regforms-hidden" id="sharedSlotsBlocked"></p>
                </div>

                <div class="mb-3">
                    <span class="form-label d-block"><?php echo Text::_('COM_REGFORMS_FD_BE_TIMESLOTS'); ?></span>
                    <p class="small text-muted mb-1"><?php echo Text::_('COM_REGFORMS_Q_TIMESLOTS_DESC'); ?></p>
                    <p class="small mb-1 regforms-hidden" id="sharedSlotsNote"></p>
                    <div id="schedTimeslotList">
                        <?php foreach (is_array($existingScheduleConfig['timeslots'] ?? null) ? $existingScheduleConfig['timeslots'] : [] as $ts) echo $timeslotRow((array) $ts); ?>
                    </div>
                    <div class="mt-1 d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-primary" id="addSchedTimeslotBtn">
                            <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_ADD_TIMESLOT'); ?>
                        </button>
                        <button type="button" class="btn btn-sm rf-btn" id="toggleSchedPasteBtn">
                            <span class="icon-clipboard" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE'); ?>
                        </button>
                    </div>
                    <div id="schedPastePanel" class="rf-panel mt-2 p-2 rounded regforms-hidden">
                        <p class="small text-muted mb-1"><?php echo Text::_('COM_REGFORMS_Q_TS_PASTE_DESC'); ?></p>
                        <textarea id="schedPasteInput" class="form-control form-control-sm" rows="3" aria-label="<?php echo Text::_('COM_REGFORMS_FD_PASTE_LABEL'); ?>" placeholder="09:00&#9;2"></textarea>
                        <div class="mt-1 d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-primary" id="schedPasteReplaceBtn"><span class="icon-upload" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE_REPLACE'); ?></button>
                            <button type="button" class="btn btn-sm rf-btn" id="schedPasteAppendBtn"><span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE_APPEND'); ?></button>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>

        <div class="col-lg-4">
            <fieldset class="options-form rf-advanced">
                <legend><?php echo Text::_('COM_REGFORMS_ADVANCED_SETTINGS'); ?></legend>
                <?php
                $code = trim((string) ($this->item->name ?? ''));
                $this->form->setFieldAttribute('name', 'description', Text::sprintf('COM_REGFORMS_Q_CODE_DESC', '[[' . ($code !== '' ? $e($code) : 'question-code') . ']]'));
                echo $this->form->renderField('name');
                ?>

                <!-- Prefill (#79; was Fill from): media/js/formfield-editor.js fills it from the page options -->
                <div class="rf-advanced-part" id="fillFromSection">
                    <h3 class="rf-advanced-heading"><?php echo Text::_('COM_REGFORMS_Q_PREFILL'); ?></h3>
                    <p class="small text-muted"><?php echo Text::_('COM_REGFORMS_Q_PREFILL_DESC'); ?></p>
                    <div class="mb-2">
                        <label for="fillFromSource" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_PREFILL_QUESTION'); ?></label>
                        <div class="rf-event-select"><select id="fillFromSource" class="form-select" aria-describedby="fillFromSourceHelp"></select></div>
                        <small class="text-muted" id="fillFromSourceHelp"><?php echo Text::_('COM_REGFORMS_Q_PREFILL_QUESTION_DESC'); ?></small>
                    </div>
                    <div class="mb-2">
                        <label for="fillFromMode" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_PREFILL_MODE'); ?></label>
                        <select id="fillFromMode" class="form-select" aria-describedby="fillFromModeHelp"></select>
                        <small class="text-muted d-block" id="fillFromModeHelp"></small>
                    </div>
                    <p class="small rf-admin-warning-text mb-0 regforms-hidden" id="fillFromHint"></p>
                    <p class="small rf-admin-warning-text mb-0 regforms-hidden" id="fillFromWarning"></p>
                </div>

                <!-- Conditional (#6; was Show only when): media/js/formfield-editor.js fills it from the page options -->
                <div class="rf-advanced-part" id="showRuleSection">
                    <h3 class="rf-advanced-heading"><?php echo Text::_('COM_REGFORMS_Q_COND'); ?></h3>
                    <p class="small text-muted" id="showRuleHelp"><?php echo Text::_('COM_REGFORMS_Q_COND_DESC'); ?></p>
                    <div class="mb-2">
                        <label for="showRuleSource" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_PREFILL_QUESTION'); ?></label>
                        <div class="rf-event-select"><select id="showRuleSource" class="form-select"></select></div>
                    </div>
                    <div class="mb-2 regforms-hidden" id="showRuleColumnWrap">
                        <label for="showRuleColumn" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_COND_COLUMN'); ?></label>
                        <div class="rf-event-select"><select id="showRuleColumn" class="form-select"></select></div>
                    </div>
                    <div class="mb-2">
                        <label for="showRuleOp" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_COND_OP'); ?></label>
                        <select id="showRuleOp" class="form-select"></select>
                    </div>
                    <div class="mb-2">
                        <label for="showRuleValue" class="form-label"><?php echo Text::_('COM_REGFORMS_Q_COND_VALUE'); ?></label>
                        <div class="rf-event-select"><select id="showRuleValue" class="form-select"></select></div>
                        <small class="text-muted regforms-hidden" id="showRuleValueHint"><?php echo Text::_('COM_REGFORMS_Q_COND_SET_HINT'); ?></small>
                    </div>
                </div>
            </fieldset>
        </div>
    </div>

    <?php if ($this->locked) : ?></fieldset><?php endif; ?>
    <input type="hidden" name="jform[field_config]" id="jform_field_config" value="<?php echo $e($existingConfig); ?>">
    <?php echo $this->form->renderField('id'); ?>
    <input type="hidden" name="jform[form_definition_id]" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="form_definition_id" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>

<!-- A new Schedule timeslot row, cloned by formfield-editor.js -->
<template id="tplSchedTimeslotRow"><?php echo $timeslotRow(); ?></template>
