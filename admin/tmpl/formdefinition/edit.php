<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Service\FormRoles;
use Joomla\Component\Regforms\Administrator\Service\TeamField;

/** @var \Joomla\Component\Regforms\Administrator\View\FormDefinition\HtmlView $this */

HTMLHelper::_('behavior.formvalidator');
HTMLHelper::_('behavior.keepalive');

/** @var Joomla\CMS\WebAsset\WebAssetManager $wa */
$wa = Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->useScript('com_regforms.form-builder-script');
$wa->useStyle('com_regforms.form-builder-styles');

$eventLabels = RegformsHelper::getEmailEventLabels();
$type = $this->item->relationship_type ?? 'division';
$e = fn ($s) => $this->escape((string) $s);
$hidden = fn (bool $hide) => $hide ? ' regforms-hidden' : '';

// Row link: Edit, or View in a hidden (locked) tournament, where the editors open read-only
$rowLink = function (string $url, string $edit, string $view) {
    $label = Text::_($this->locked ? $view : $edit);

    return '<a href="' . $url . '" class="btn btn-sm rf-btn rf-icon-btn" title="' . $label . '" aria-label="' . $label . '"><span class="'
        . ($this->locked ? 'icon-eye' : 'icon-edit') . '" aria-hidden="true"></span></a>';
};

// Schedule configuration (stored JSON) and its parts
$defaultEventLength = 30;
$defaultPassingTime = 10;
$schedConfig = !empty($this->item->schedule_config)
    ? (is_string($this->item->schedule_config) ? json_decode($this->item->schedule_config, true) : (array) $this->item->schedule_config)
    : [];
$schedConfig = is_array($schedConfig) ? $schedConfig : [];
$schedOn = FormRoles::hasSchedule($this->item->schedule_config ?? null);
$schedVariant = $schedConfig['variant'] ?? 'single_select';
$fieldRefs = $schedConfig['fieldRefs'] ?? [];
$blockEvents = $schedConfig['blockEvents'] ?? [];
$solverConfig = is_array($schedConfig['solverConfig'] ?? null) ? $schedConfig['solverConfig'] : [];
$pairing = \Joomla\Component\Regforms\Site\Service\PairConfig::of($schedConfig);
$pairQuestions = array_values(array_filter($this->fields ?? [], fn ($f) => $f->field_type === 'SCHEDULE'));

// P15: one timeslot row of a block event (a stored day is kept, not shown); also the template for new rows
$timeslotRow = function (array $ts = []) use ($e) {
    ob_start(); ?>
    <div class="timeslot-row rf-dense-row" data-day="<?php echo $e($ts['day'] ?? ''); ?>">
        <input type="time" class="form-control form-control-sm ts-time ts-time-input" aria-label="<?php echo Text::_('COM_REGFORMS_FD_TS_TIME'); ?>" value="<?php echo $e($ts['startTime'] ?? ''); ?>">
        <input type="text" class="form-control form-control-sm ts-teams" aria-label="<?php echo Text::_('COM_REGFORMS_FD_TS_TEAMS'); ?>" placeholder="<?php echo Text::_('COM_REGFORMS_FD_TS_TEAMS_HINT'); ?>" value="<?php echo $e($ts['teams'] ?? ''); ?>">
        <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-timeslot-btn" title="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_TIMESLOT'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_TIMESLOT'); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
    </div>
    <?php return ob_get_clean();
};
// One block event; also the template for a new one
$blockCard = function (array $be = []) use ($e, $timeslotRow, $defaultEventLength, $defaultPassingTime) {
    ob_start(); ?>
    <div class="card mb-3 block-event-entry">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <h6 class="mb-0"><?php echo Text::_('COM_REGFORMS_FD_BLOCK_EVENT'); ?></h6>
                <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-block-event-btn" title="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_BLOCK_EVENT'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_BLOCK_EVENT'); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
            </div>
            <div class="row mb-2 rf-block-event-fields">
                <label class="col-md-4">
                    <span class="form-label d-block"><?php echo Text::_('COM_REGFORMS_FD_BE_FULL_NAME'); ?></span>
                    <span class="rf-event-select d-block"><select class="form-select be-fullName" data-value="<?php echo $e($be['fullName'] ?? ''); ?>"></select></span>
                </label>
                <label class="col-6 col-md-2">
                    <span class="form-label d-block"><?php echo Text::_('COM_REGFORMS_FD_BE_ABBR'); ?></span>
                    <input type="text" class="form-control be-abbreviation" value="<?php echo $e($be['abbreviation'] ?? ''); ?>">
                </label>
                <label class="col-6 col-md-2">
                    <span class="form-label d-block"><?php echo Text::_('COM_REGFORMS_FD_BE_LENGTH'); ?></span>
                    <input type="number" class="form-control be-length" value="<?php echo (int) ($be['length'] ?? $defaultEventLength); ?>" min="1">
                </label>
                <label class="col-6 col-md-2">
                    <span class="form-label d-block"><?php echo Text::_('COM_REGFORMS_FD_BE_PASSING'); ?></span>
                    <input type="number" class="form-control be-passingTime" value="<?php echo (int) ($be['passingTime'] ?? $defaultPassingTime); ?>" min="0">
                </label>
            </div>
            <div class="rf-be-timeslots">
                <span class="form-label d-block"><?php echo Text::_('COM_REGFORMS_FD_BE_TIMESLOTS'); ?></span>
                <p class="small text-muted mb-1 be-team-summary" aria-live="polite"></p>
                <div class="be-timeslot-list">
                    <?php foreach (is_array($be['timeslots'] ?? null) ? $be['timeslots'] : [] as $ts) echo $timeslotRow((array) $ts); ?>
                </div>
                <p class="small text-muted mt-1 mb-1"><?php echo Text::_('COM_REGFORMS_FD_TS_TEAMS_HELP'); ?></p>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-sm rf-btn add-timeslot-btn"><span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_ADD_TIMESLOT'); ?></button>
                    <button type="button" class="btn btn-sm rf-btn toggle-be-paste-btn"><span class="icon-clipboard" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE'); ?></button>
                </div>
                <div class="be-paste-panel rf-panel mt-2 p-2 rounded regforms-hidden">
                    <p class="small text-muted mb-1"><?php echo Text::_('COM_REGFORMS_FD_PASTE_DESC'); ?></p>
                    <textarea class="form-control form-control-sm be-paste-input" rows="3" aria-label="<?php echo Text::_('COM_REGFORMS_FD_PASTE_LABEL'); ?>" placeholder="09:00&#9;1-15, 22"></textarea>
                    <div class="mt-1 d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-primary be-paste-replace-btn"><span class="icon-upload" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE_REPLACE'); ?></button>
                        <button type="button" class="btn btn-sm rf-btn be-paste-append-btn"><span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_PASTE_APPEND'); ?></button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php return ob_get_clean();
};
$pairRow = function (array $pr = []) use ($e) {
    ob_start(); ?>
    <div class="pair-row rf-dense-row">
        <input type="text" class="form-control form-control-sm solver-team-input pr-main" placeholder="<?php echo Text::_('COM_REGFORMS_FD_PAIR_MAIN'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_PAIR_MAIN'); ?>" value="<?php echo $e($pr['main'] ?? ''); ?>">
        <input type="text" class="form-control form-control-sm solver-team-input pr-alt" placeholder="<?php echo Text::_('COM_REGFORMS_FD_PAIR_ALT'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_PAIR_ALT'); ?>" value="<?php echo $e($pr['alternate'] ?? ''); ?>">
        <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-pair-row-btn" title="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_PAIR'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_PAIR'); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
    </div>
    <?php return ob_get_clean();
};
$cutoffRow = function (array $co = []) use ($e) {
    ob_start(); ?>
    <div class="solver-cutoff-row rf-dense-row">
        <input type="number" class="form-control form-control-sm solver-team-input sc-maxTeam" min="1" step="1" placeholder="<?php echo Text::_('COM_REGFORMS_FD_CUTOFF_MAX'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_CUTOFF_MAX'); ?>" value="<?php echo $e($co['maxTeamNumber'] ?? ''); ?>">
        <input type="time" class="form-control form-control-sm ts-time-input sc-latestStart" aria-label="<?php echo Text::_('COM_REGFORMS_FD_CUTOFF_LATEST'); ?>" value="<?php echo $e($co['latestStartTime'] ?? ''); ?>">
        <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-solver-row-btn" title="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_CUTOFF'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_REMOVE_CUTOFF'); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
    </div>
    <?php return ob_get_clean();
};
// A field-reference select: every question of the tournament, grouped by form (with its role)
$refSelect = function (string $id, string $key) use ($e, $fieldRefs) {
    $out = '<select class="form-select" id="' . $id . '" aria-describedby="' . $id . 'Help"><option value="0">' . Text::_('COM_REGFORMS_FD_SELECT_QUESTION') . '</option>';
    foreach ($this->tournamentFields ?? [] as $fg) {
        $out .= '<optgroup label="' . $e(Text::sprintf('COM_REGFORMS_FD_FORM_WITH_ROLE', $fg->formTitle, FormRoles::label($this->roles[$fg->formId] ?? $fg->relationshipType))) . '">';
        foreach ($fg->fields as $f) {
            $out .= '<option value="' . (int) $f->id . '"' . ((int) ($fieldRefs[$key] ?? 0) === (int) $f->id ? ' selected' : '') . '>'
                . $e(Text::sprintf('COM_REGFORMS_FD_QUESTION_OPTION', $f->label, $f->name, $this->fieldTypes[$f->field_type]['label'] ?? $f->field_type)) . '</option>';
        }
        $out .= '</optgroup>';
    }

    return $out . '</select>';
};
// The summary line of the collapsed schedule configuration (form-definition-editor.js keeps it current)
$refsSet = count(array_filter(['teamNumberFieldId', 'studentNameFieldId', 'studentEventsFieldId'], fn ($k) => (int) ($fieldRefs[$k] ?? 0) > 0));
$schedSummary = implode(' · ', [
    Text::_($schedVariant === 'availability' ? 'COM_REGFORMS_FD_VARIANT_AVAIL_SHORT' : 'COM_REGFORMS_FD_VARIANT_SINGLE_SHORT'),
    Text::sprintf('COM_REGFORMS_FD_SUMMARY_REFS', $refsSet),
    Text::plural('COM_REGFORMS_FD_N_BLOCK_EVENTS', count($blockEvents)),
]);
?>
<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) $this->item->id); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">
    <?php if ($this->locked) : ?><fieldset class="rf-locked" disabled><?php endif; ?>
    <?php if ($this->preset) : ?>
        <div class="alert alert-info" id="formPresetNote"><?php echo Text::sprintf('COM_REGFORMS_FD_PRESET_NOTE', '<strong>' . $e($this->preset['label']) . '</strong>'); ?></div>
    <?php endif; ?>

    <!-- N24: the form's own settings beside Advanced settings; the schedule configuration, questions and emails full width below -->
    <div class="row">
        <div class="col-lg-8">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_SECTION_FORM'); ?></legend>
                <?php
                // The Form Type's help: one line per type, the current one shown (form-definition-editor.js swaps them)
                $typeHelp = '<span id="formTypeHelp">';
                foreach (['division', 'sub_form', 'linked'] as $t) {
                    $typeHelp .= '<span data-type="' . $t . '"' . ($t !== $type ? ' class="regforms-hidden"' : '') . '>' . Text::_('COM_REGFORMS_FD_TYPE_HELP_' . strtoupper($t)) . '</span>';
                }
                $typeHelp .= '</span>';
                ?>
                <?php if ($this->typeFixed) : ?>
                    <!-- P11: fixed once the form has questions or attached forms -->
                    <div class="control-group" id="formTypeFixed">
                        <div class="control-label"><span class="form-label"><?php echo Text::_('COM_REGFORMS_FIELD_RELATIONSHIP_TYPE'); ?></span></div>
                        <div class="controls">
                            <span class="badge rf-chip rf-tag"><?php echo $e(FormRoles::label($this->role)); ?></span>
                            <span class="rf-type-name"><?php echo $e(FormRoles::label($type)); ?></span>
                            <input type="hidden" name="jform[relationship_type]" id="jform_relationship_type" value="<?php echo $e($type); ?>">
                            <div class="form-text"><?php echo $typeHelp; ?> <?php echo Text::sprintf('COM_REGFORMS_FD_TYPE_FIXED', Text::plural('COM_REGFORMS_FD_N_QUESTIONS', $this->structureCounts[0]),
                                Text::plural('COM_REGFORMS_FD_N_ATTACHED', $this->structureCounts[1])); ?></div>
                        </div>
                    </div>
                <?php else : ?>
                    <?php $this->form->setFieldAttribute('relationship_type', 'description', $typeHelp); ?>
                    <?php echo $this->form->renderField('relationship_type'); ?>
                <?php endif; ?>

                <div id="parentFormGroup" class="control-group<?php echo $hidden($type === 'division'); ?>">
                    <div class="control-label">
                        <label for="jform_parent_form_id"><?php echo Text::_('COM_REGFORMS_FD_ATTACHED_TO'); ?><span class="star" aria-hidden="true">&#160;*</span></label>
                    </div>
                    <div class="controls">
                        <select name="jform[parent_form_id]" id="jform_parent_form_id" class="form-select" aria-describedby="parentFormHelp">
                            <option value=""><?php echo Text::_('COM_REGFORMS_FD_SELECT_FORM'); ?></option>
                            <?php foreach ($this->attachOptions as $fd) : ?>
                                <option value="<?php echo (int) $fd->id; ?>"<?php if ((int) ($this->item->parent_form_id ?? 0) === (int) $fd->id) echo ' selected'; ?>>
                                    <?php echo $e(Text::sprintf('COM_REGFORMS_FD_FORM_WITH_ROLE', $fd->title, FormRoles::label($this->roles[(int) $fd->id] ?? $fd->relationship_type))); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text" id="parentFormHelp"><?php echo Text::_(empty($this->item->id) ? 'COM_REGFORMS_FD_ATTACHED_TO_NEW_DESC' : 'COM_REGFORMS_FD_ATTACHED_TO_DESC'); ?></div>
                    </div>
                </div>

                <div id="maxInstancesGroup"<?php if ($type !== 'sub_form') echo ' class="regforms-hidden"'; ?>>
                    <?php echo $this->form->renderField('max_instances'); ?>
                </div>
                <?php echo $this->form->renderField('title'); ?>
                <?php echo $this->form->renderField('display_title'); ?>
                <!-- P10: families see a division's or linked form's description, never a sub-form's -->
                <div id="descriptionGroup"<?php if ($type === 'sub_form') echo ' class="regforms-hidden"'; ?>>
                    <?php echo $this->form->renderField('description'); ?>
                </div>
                <?php echo $this->form->renderField('notes'); ?>
            </fieldset>
        </div>
        <div class="col-lg-4">
            <fieldset class="options-form rf-advanced">
                <legend><?php echo Text::_('COM_REGFORMS_ADVANCED_SETTINGS'); ?></legend>
                <?php echo $this->form->renderField('code'); ?>
                <?php
                // Team field (divisions): a one-choice question of this form; its options are the expected teams
                $teamFieldId = (int) ($this->item->team_field_id ?? 0);
                $teamChoices = array_filter($this->fields, fn ($f) => in_array($f->field_type, TeamField::TYPES, true));
                $teamStale = $teamFieldId && !in_array($teamFieldId, array_map(fn ($f) => (int) $f->id, $teamChoices), true);
                ?>
                <div id="teamFieldGroup" class="control-group<?php echo $hidden($type !== 'division'); ?>">
                    <div class="control-label">
                        <label for="jform_team_field_id"><?php echo Text::_('COM_REGFORMS_FD_TEAM_FIELD'); ?></label>
                    </div>
                    <div class="controls">
                        <select name="jform[team_field_id]" id="jform_team_field_id" class="form-select" aria-describedby="teamFieldHelp">
                            <option value="0"><?php echo Text::_('COM_REGFORMS_FD_TEAM_FIELD_NONE'); ?></option>
                            <?php foreach ($teamChoices as $f) : ?>
                                <option value="<?php echo (int) $f->id; ?>"<?php if ($teamFieldId === (int) $f->id) echo ' selected'; ?>><?php echo $e($f->label); ?></option>
                            <?php endforeach; ?>
                            <?php if ($teamStale) : ?>
                                <option value="<?php echo $teamFieldId; ?>" selected><?php echo Text::sprintf('COM_REGFORMS_FD_TEAM_FIELD_STALE', $teamFieldId); ?></option>
                            <?php endif; ?>
                        </select>
                        <?php if ($teamStale) : ?>
                            <span class="badge rf-chip rf-error mt-1"><?php echo Text::_('COM_REGFORMS_FD_TEAM_FIELD_CHOOSE'); ?></span>
                        <?php endif; ?>
                        <div class="form-text" id="teamFieldHelp"><?php echo Text::_('COM_REGFORMS_FD_TEAM_FIELD_DESC'); ?><?php if (!$teamChoices && !$teamStale) echo ' ' . Text::_('COM_REGFORMS_FD_TEAM_FIELD_NONE_YET'); ?></div>
                    </div>
                </div>
                <?php echo $this->form->renderField('self_scheduling'); ?>
            </fieldset>
        </div>
    </div>

    <div class="row mt-4<?php echo $hidden(!$schedOn); ?>" id="scheduleConfigSection">
        <div class="col-12">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_FD_SCHEDULE'); ?></legend>
                <details id="scheduleConfigDetails" class="regforms-collapsible">
                <summary><?php echo Text::_('COM_REGFORMS_FD_SCHEDULE_SUMMARY'); ?> <span class="rf-summary-meta" id="scheduleSummary"><?php echo $e($schedSummary); ?></span></summary>

                <fieldset class="mb-3 mt-3" id="schedVariant" aria-describedby="schedVariantHelp">
                    <legend class="form-label fw-bold fs-6"><?php echo Text::_('COM_REGFORMS_FD_VARIANT'); ?></legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="sched_variant" id="schedVariantSingle" value="single_select"<?php if ($schedVariant === 'single_select') echo ' checked'; ?>>
                        <label class="form-check-label" for="schedVariantSingle"><?php echo Text::_('COM_REGFORMS_FD_VARIANT_SINGLE'); ?></label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="sched_variant" id="schedVariantAvail" value="availability"<?php if ($schedVariant === 'availability') echo ' checked'; ?>>
                        <label class="form-check-label" for="schedVariantAvail"><?php echo Text::_('COM_REGFORMS_FD_VARIANT_AVAIL'); ?></label>
                    </div>
                    <p class="small text-muted mt-1 mb-0" id="schedVariantHelp"><?php echo Text::_('COM_REGFORMS_FD_VARIANT_DESC'); ?></p>
                </fieldset>

                <h5><?php echo Text::_('COM_REGFORMS_FD_REFS'); ?></h5>
                <p class="text-muted"><?php echo Text::_('COM_REGFORMS_FD_REFS_DESC'); ?></p>
                <div class="row mb-3">
                    <?php foreach (['schedRefTeamNumber' => ['teamNumberFieldId', 'TEAM_NUMBER'], 'schedRefStudentName' => ['studentNameFieldId', 'STUDENT_NAME'],
                        'schedRefStudentEvents' => ['studentEventsFieldId', 'STUDENT_EVENTS']] as $id => [$key, $k]) : ?>
                    <div class="col-md-4 mb-2">
                        <label class="form-label fw-bold" for="<?php echo $id; ?>"><?php echo Text::_('COM_REGFORMS_FD_REF_' . $k); ?></label>
                        <?php echo $refSelect($id, $key); ?>
                        <small class="text-muted" id="<?php echo $id; ?>Help"><?php echo Text::_('COM_REGFORMS_FD_REF_' . $k . '_DESC'); ?></small>
                    </div>
                    <?php endforeach; ?>
                </div>

                <hr>
                <h5><?php echo Text::_('COM_REGFORMS_FD_BLOCK_EVENTS'); ?></h5>
                <p class="text-muted"><?php echo Text::_('COM_REGFORMS_FD_BLOCK_EVENTS_DESC'); ?></p>
                <div id="blockEventsContainer">
                    <?php foreach ($blockEvents as $be) echo $blockCard((array) $be); ?>
                </div>
                <button type="button" class="btn btn-sm btn-primary mb-3" id="addBlockEventBtn">
                    <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_ADD_BLOCK_EVENT'); ?>
                </button>

                <hr>
                <h5><?php echo Text::_('COM_REGFORMS_FD_PAIRS'); ?></h5>
                <p class="text-muted mb-2"><?php echo Text::_('COM_REGFORMS_FD_PAIRS_DESC'); ?></p>
                <div id="pairRowsContainer">
                    <?php foreach ($pairing['pairs'] as $pr) echo $pairRow($pr); ?>
                </div>
                <button type="button" class="btn btn-sm btn-primary mt-1 mb-3" id="addPairBtn">
                    <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_ADD_PAIR'); ?>
                </button>

                <h6 class="mt-3"><?php echo Text::_('COM_REGFORMS_FD_PAIR_EVENTS'); ?></h6>
                <p class="small text-muted mb-1"><?php echo Text::_('COM_REGFORMS_FD_PAIR_EVENTS_DESC'); ?></p>
                <div id="pairEvents" class="pair-events mb-3">
                    <?php foreach ($pairQuestions as $q) : ?>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input pair-event" id="pairEvent<?php echo (int) $q->id; ?>" value="<?php echo (int) $q->id; ?>"<?php echo in_array((int) $q->id, $pairing['fieldIds'], true) ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="pairEvent<?php echo (int) $q->id; ?>"><?php echo $e($q->label); ?><?php
                            $full = trim((string) (($q->field_config ?? [])['fullName'] ?? ''));
                            echo $full !== '' && $full !== $q->label ? ' <span class="text-muted">(' . $e($full) . ')</span>' : ''; ?></label>
                    </div>
                    <?php endforeach; ?>
                    <?php if (!$pairQuestions) : ?>
                        <p class="small text-muted mb-0"><?php echo Text::_('COM_REGFORMS_FD_PAIR_EVENTS_NONE'); ?></p>
                    <?php endif; ?>
                </div>

                <h6 class="mt-3"><?php echo Text::_('COM_REGFORMS_FD_PAIR_ALLOW'); ?></h6>
                <p class="small text-muted mb-1"><?php echo Text::_('COM_REGFORMS_FD_PAIR_ALLOW_DESC'); ?></p>
                <div id="pairAllow" class="mb-3">
                    <?php foreach (['overlapAfter' => 'OVERLAP_AFTER', 'apartAfter' => 'APART_AFTER', 'overlapBefore' => 'OVERLAP_BEFORE'] as $key => $k) : ?>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input pair-allow" id="pairAllow-<?php echo $key; ?>" value="<?php echo $key; ?>"<?php echo $pairing['allow'][$key] ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="pairAllow-<?php echo $key; ?>"><?php echo Text::_('COM_REGFORMS_FD_PAIR_' . $k); ?></label>
                    </div>
                    <?php endforeach; ?>
                    <p class="small text-muted mt-1 mb-0"><?php echo Text::_('COM_REGFORMS_FD_PAIR_ALLOW_NOTE'); ?></p>
                </div>
                <div class="form-check mb-2">
                    <input type="checkbox" class="form-check-input" id="pairCoachesMayBreak" aria-describedby="pairCoachesMayBreakHelp"<?php echo $pairing['coachesMayBreak'] ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="pairCoachesMayBreak"><?php echo Text::_('COM_REGFORMS_FD_PAIR_MAY_BREAK'); ?></label>
                    <div class="small text-muted" id="pairCoachesMayBreakHelp"><?php echo Text::_('COM_REGFORMS_FD_PAIR_MAY_BREAK_DESC'); ?></div>
                </div>
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" id="pairCloserElsewhere" aria-describedby="pairCloserElsewhereHelp"<?php echo $pairing['closerElsewhere'] ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="pairCloserElsewhere"><?php echo Text::_('COM_REGFORMS_FD_PAIR_CLOSER'); ?></label>
                    <div class="small text-muted" id="pairCloserElsewhereHelp"><?php echo Text::_('COM_REGFORMS_FD_PAIR_CLOSER_DESC'); ?></div>
                </div>

                <hr>
                <h5><?php echo Text::_('COM_REGFORMS_FD_SOLVER'); ?></h5>
                <p class="text-muted"><?php echo Text::_('COM_REGFORMS_FD_SOLVER_DESC'); ?></p>

                <h6 class="mt-3"><?php echo Text::_('COM_REGFORMS_FD_CUTOFFS'); ?></h6>
                <p class="small text-muted mb-1"><?php echo Text::_('COM_REGFORMS_FD_CUTOFFS_DESC'); ?></p>
                <div id="solverCutoffsContainer">
                    <?php foreach (array_filter(is_array($solverConfig['teamCutoffs'] ?? null) ? $solverConfig['teamCutoffs'] : [], 'is_array') as $co) echo $cutoffRow($co); ?>
                </div>
                <button type="button" class="btn btn-sm btn-primary mt-1 mb-3" id="addSolverCutoffBtn">
                    <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_FD_ADD_CUTOFF'); ?>
                </button>

                </details>

                <input type="hidden" name="jform[schedule_config]" id="jform_schedule_config"
                       value="<?php echo $e($this->item->schedule_config ?? ''); ?>">
            </fieldset>
        </div>
    </div>

    <?php if (!empty($this->item->id)) : ?>
    <!-- Questions: drag-and-drop order, saved with the form (N25) -->
    <div class="row mt-4">
        <div class="col-12">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_FD_QUESTIONS'); ?></legend>
                <?php if (!$this->fields) : ?>
                    <p class="text-muted" id="noQuestions"><?php echo Text::_('COM_REGFORMS_FD_NO_QUESTIONS'); ?></p>
                <?php endif; ?>

                <div id="formFieldsList" class="form-builder-fields"
                     data-form-definition-id="<?php echo (int) $this->item->id; ?>"
                     data-token="<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>"
                     data-field-types="<?php echo $e(json_encode($this->fieldTypes)); ?>">

                    <?php foreach ($this->fields as $field) : ?>
                        <div class="rf-item-row field-row card mb-2" data-field-id="<?php echo $field->id; ?>">
                            <div class="card-body">
                                <?php if (!$this->locked) : ?><span class="drag-handle" title="<?php echo Text::_('COM_REGFORMS_TREE_DRAG'); ?>">&#x2630;</span>
                                <input type="hidden" name="jform[field_order][]" value="<?php echo (int) $field->id; ?>"><?php endif; ?>
                                <span class="badge rf-chip rf-tag"><?php echo $e($this->fieldTypes[$field->field_type]['label'] ?? $field->field_type); ?></span>
                                <strong class="rf-item-title"><?php echo $e($field->label); ?></strong>
                                <?php if ($field->required) : ?>
                                    <span class="badge rf-chip rf-tag"><?php echo Text::_('COM_REGFORMS_FD_CHIP_REQUIRED'); ?></span>
                                <?php endif; ?>
                                <?php if (isset($this->showRules[$field->id])) : $rule = $this->showRules[$field->id]; ?>
                                    <?php if ($rule['problem'] !== null) : ?>
                                        <span class="badge rf-chip rf-error rf-rule-chip" title="<?php echo $e($rule['problem']); ?>"><?php echo Text::_('COM_REGFORMS_FD_CHIP_RULE_BROKEN'); ?></span>
                                    <?php else : ?>
                                        <span class="badge rf-chip rf-tag rf-rule-chip" title="<?php echo $e($rule['text']); ?>"><?php echo Text::_('COM_REGFORMS_FD_CHIP_CONDITIONAL'); ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if (isset($this->fills[$field->id])) : $fill = $this->fills[$field->id]; ?>
                                    <?php if ($fill['problem'] !== null) : ?>
                                        <span class="badge rf-chip rf-error rf-fill-chip" title="<?php echo $e($fill['problem']); ?>"><?php echo Text::_('COM_REGFORMS_FD_CHIP_FILL_BROKEN'); ?></span>
                                    <?php else : ?>
                                        <span class="badge rf-chip rf-tag rf-fill-chip" title="<?php echo $e($fill['text']); ?>"><?php echo $e($fill['chip']); ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php echo $rowLink(Route::_('index.php?option=com_regforms&task=formfield.edit&id=' . $field->id . '&form_definition_id=' . $this->item->id),
                                    'COM_REGFORMS_FD_EDIT_QUESTION', 'COM_REGFORMS_FD_VIEW_QUESTION'); ?>
                                <?php if (!$this->locked) : ?>
                                <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn field-delete-btn"
                                        data-field-id="<?php echo $field->id; ?>" title="<?php echo Text::_('COM_REGFORMS_FD_DELETE_QUESTION'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_DELETE_QUESTION'); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if (!$this->locked) : ?>
                <div class="mt-3">
                    <a href="<?php echo Route::_('index.php?option=com_regforms&task=formfield.add&form_definition_id=' . $this->item->id); ?>"
                       class="btn btn-sm btn-primary">
                        <span class="icon-plus" aria-hidden="true"></span>
                        <?php echo Text::_('COM_REGFORMS_FD_ADD_QUESTION'); ?>
                    </a>
                </div>
                <?php endif; ?>
            </fieldset>
        </div>
    </div>

    <!-- Email Templates -->
    <div class="row mt-4">
        <div class="col-12">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_FD_EMAILS'); ?></legend>

                <?php if (empty($this->emailTemplates)) : ?>
                    <p class="text-muted"><?php echo Text::_('COM_REGFORMS_FD_NO_EMAILS'); ?></p>
                <?php else : ?>
                    <div id="emailTemplatesList">
                        <?php foreach ($this->emailTemplates as $et) : ?>
                            <div class="rf-item-row email-template-row card mb-2" data-template-id="<?php echo (int) $et->id; ?>">
                                <div class="card-body">
                                    <span class="badge rf-chip rf-tag"><?php echo $e($eventLabels[$et->event] ?? $et->event); ?></span>
                                    <strong class="rf-item-title"><?php echo $e($et->subject); ?></strong>
                                    <?php if ($et->enabled) : ?>
                                        <span class="badge rf-chip rf-done"><?php echo Text::_('COM_REGFORMS_FD_CHIP_ENABLED'); ?></span>
                                    <?php else : ?>
                                        <span class="badge rf-chip rf-neutral"><?php echo Text::_('COM_REGFORMS_FD_CHIP_DISABLED'); ?></span>
                                    <?php endif; ?>
                                    <?php echo $rowLink(Route::_('index.php?option=com_regforms&task=emailtemplate.edit&id=' . $et->id), 'COM_REGFORMS_FD_EDIT_EMAIL', 'COM_REGFORMS_FD_VIEW_EMAIL'); ?>
                                    <?php if (!$this->locked) : ?>
                                    <button type="button" class="btn btn-sm rf-btn email-template-duplicate-btn"
                                            data-template-id="<?php echo $et->id; ?>"><?php echo Text::_('COM_REGFORMS_FD_DUPLICATE'); ?></button>
                                    <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn email-template-delete-btn"
                                            data-template-id="<?php echo $et->id; ?>" title="<?php echo Text::_('COM_REGFORMS_FD_DELETE_EMAIL'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_FD_DELETE_EMAIL'); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if (!$this->locked) : ?>
                <div class="mt-2">
                    <a href="<?php echo Route::_('index.php?option=com_regforms&task=emailtemplate.add&form_definition_id=' . $this->item->id); ?>"
                       class="btn btn-sm btn-primary">
                        <span class="icon-plus" aria-hidden="true"></span>
                        <?php echo Text::_('COM_REGFORMS_FD_ADD_EMAIL'); ?>
                    </a>
                </div>
                <?php endif; ?>
            </fieldset>
        </div>
    </div>
    <?php else : ?>
    <p class="text-muted mt-4" id="saveFirstNote"><?php echo Text::_('COM_REGFORMS_FD_SAVE_FIRST'); ?></p>
    <?php endif; ?>

    <?php if ($this->locked) : ?></fieldset><?php endif; ?>
    <?php echo $this->form->renderField('id'); ?>
    <?php echo $this->form->renderField('tournament_id'); ?>
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>

<!-- New rows, cloned by form-definition-editor.js -->
<template id="tplBlockEvent"><?php echo $blockCard(); ?></template>
<template id="tplTimeslotRow"><?php echo $timeslotRow(); ?></template>
<template id="tplPairRow"><?php echo $pairRow(); ?></template>
<template id="tplCutoffRow"><?php echo $cutoffRow(); ?></template>
