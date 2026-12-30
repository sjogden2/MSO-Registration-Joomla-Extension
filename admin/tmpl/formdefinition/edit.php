<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Service\TeamField;

/** @var \Joomla\Component\Regforms\Administrator\View\FormDefinition\HtmlView $this */

HTMLHelper::_('behavior.formvalidator');
HTMLHelper::_('behavior.keepalive');

/** @var Joomla\CMS\WebAsset\WebAssetManager $wa */
$wa = Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->useScript('com_regforms.form-builder-script');
$wa->useStyle('com_regforms.form-builder-styles');

$eventLabels = RegformsHelper::getEmailEventLabels();
?>

<?php
// Row link: Edit, or View in a hidden (locked) tournament, where the editors open read-only
$viewOrEdit = fn (string $what) => $this->locked
    ? 'title="View ' . $what . '" aria-label="View ' . $what . '"><span class="icon-eye" aria-hidden="true"></span>'
    : 'title="Edit ' . $what . '" aria-label="Edit ' . $what . '"><span class="icon-edit" aria-hidden="true"></span>';
?>
<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) $this->item->id); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">
    <?php if ($this->locked) : ?><fieldset class="rf-locked" disabled><?php endif; ?>
    <?php if ($this->preset) : ?>
        <div class="alert alert-info" id="formPresetNote">New form from the <strong><?php echo $this->escape($this->preset['label']); ?></strong> preset. Every setting can still be changed.</div>
    <?php endif; ?>

    <div class="row">
        <div class="col-lg-8">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_FORMDEFINITION_DETAILS'); ?></legend>
                <?php echo $this->form->renderField('relationship_type'); ?>

                <div id="parentFormGroup" class="control-group<?php if (($this->item->relationship_type ?? 'division') === 'division') echo ' regforms-hidden'; ?>">
                    <div class="control-label">
                        <label for="jform_parent_form_id">Attached to</label>
                    </div>
                    <div class="controls">
                        <select name="jform[parent_form_id]" id="jform_parent_form_id" class="form-select">
                            <option value="">— Select a form —</option>
                            <?php foreach ($this->otherFormDefs as $fd) : ?>
                                <option value="<?php echo $fd->id; ?>"
                                    <?php if (($this->item->parent_form_id ?? 0) == $fd->id) echo 'selected'; ?>>
                                    <?php echo $this->escape($fd->title); ?>
                                    (<?php echo $fd->relationship_type; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <?php echo $this->form->renderField('title'); ?>
                <?php echo $this->form->renderField('display_title'); ?>
                <?php echo $this->form->renderField('code'); ?>
                <?php echo $this->form->renderField('description'); ?>
            </fieldset>
        </div>
        <div class="col-lg-4">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_SETTINGS'); ?></legend>
                <div id="maxInstancesGroup"<?php if (($this->item->relationship_type ?? 'division') !== 'sub_form') echo ' class="regforms-hidden"'; ?>>
                    <?php echo $this->form->renderField('max_instances'); ?>
                </div>
                <?php
                // Team field (divisions): a one-choice question of this form; its options are the expected teams
                $teamFieldId = (int) ($this->item->team_field_id ?? 0);
                $teamChoices = array_filter($this->fields, fn ($f) => in_array($f->field_type, TeamField::TYPES, true));
                $teamStale = $teamFieldId && !in_array($teamFieldId, array_map(fn ($f) => (int) $f->id, $teamChoices), true);
                ?>
                <div id="teamFieldGroup" class="control-group<?php if (($this->item->relationship_type ?? 'division') !== 'division') echo ' regforms-hidden'; ?>">
                    <div class="control-label">
                        <label for="jform_team_field_id">Team field</label>
                    </div>
                    <div class="controls">
                        <select name="jform[team_field_id]" id="jform_team_field_id" class="form-select">
                            <option value="0">— None —</option>
                            <?php foreach ($teamChoices as $f) : ?>
                                <option value="<?php echo (int) $f->id; ?>"<?php if ($teamFieldId === (int) $f->id) echo ' selected'; ?>>
                                    <?php echo $this->escape($f->label); ?>
                                </option>
                            <?php endforeach; ?>
                            <?php if ($teamStale) : ?>
                                <option value="<?php echo $teamFieldId; ?>" selected>Question #<?php echo $teamFieldId; ?> (not a Dropdown or Multiple Choice question of this form)</option>
                            <?php endif; ?>
                        </select>
                        <?php if ($teamStale) : ?>
                            <span class="badge rf-chip rf-error mt-1">Choose another team field</span>
                        <?php endif; ?>
                        <div class="form-text">Each choice of this Dropdown or Multiple Choice question is one expected team. The Submissions page then lists every team, registered or not, and counts teams per linked form.<?php if (!$teamChoices && !$teamStale) : ?> This form has no such question yet.<?php endif; ?></div>
                    </div>
                </div>
                <div class="control-group">
                    <div class="controls">
                        <label class="form-check-label">
                            <input type="checkbox" id="enableScheduleConfig" class="form-check-input"
                                <?php if (!empty($this->item->schedule_config)) echo 'checked'; ?>>
                            Enable schedule configuration
                        </label>
                    </div>
                </div>
            </fieldset>
        </div>
    </div>

    <?php
    $defaultEventLength  = 30;
    $defaultPassingTime  = 10;

    $schedConfig = !empty($this->item->schedule_config)
        ? (is_string($this->item->schedule_config) ? json_decode($this->item->schedule_config, true) : (array) $this->item->schedule_config)
        : [];
    $schedVariant = $schedConfig['variant'] ?? 'single_select';
    $fieldRefs = $schedConfig['fieldRefs'] ?? [];
    $blockEvents = $schedConfig['blockEvents'] ?? [];
    $solverConfig = is_array($schedConfig['solverConfig'] ?? null) ? $schedConfig['solverConfig'] : [];
    $pairing = \Joomla\Component\Regforms\Site\Service\PairConfig::of($schedConfig);
    $pairQuestions = array_values(array_filter($this->fields ?? [], fn ($f) => $f->field_type === 'SCHEDULE'));
    ?>
    <div class="row mt-4<?php if (empty($this->item->schedule_config)) echo ' regforms-hidden'; ?>" id="scheduleConfigSection">
        <div class="col-12">
            <fieldset class="options-form">
                <legend>Schedule Configuration</legend>
                <details id="scheduleConfigDetails" class="regforms-collapsible">
                <summary>Variant, field references and block events</summary>

                <div class="row mb-3 mt-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Schedule Variant</label>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="sched_variant" id="schedVariantSingle"
                                   value="single_select" <?php if ($schedVariant === 'single_select') echo 'checked'; ?>>
                            <label class="form-check-label" for="schedVariantSingle">Single Timeslot Selection</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="sched_variant" id="schedVariantAvail"
                                   value="availability" <?php if ($schedVariant === 'availability') echo 'checked'; ?>>
                            <label class="form-check-label" for="schedVariantAvail">Availability Marking</label>
                        </div>
                    </div>
                </div>

                <?php
                // Build grouped field options for dropdowns
                $tournamentFieldGroups = $this->tournamentFields ?? [];
                ?>
                <div class="row mb-3">
                    <div class="col-md-4">
                        <label class="form-label fw-bold" for="schedRefTeamNumber">Team Number Field</label>
                        <select class="form-select" id="schedRefTeamNumber">
                            <option value="0">— Select field —</option>
                            <?php foreach ($tournamentFieldGroups as $fg) : ?>
                                <optgroup label="<?php echo $this->escape($fg->formTitle); ?> (<?php echo $fg->relationshipType; ?>)">
                                    <?php foreach ($fg->fields as $f) : ?>
                                        <option value="<?php echo (int) $f->id; ?>"
                                            <?php if ((int) ($fieldRefs['teamNumberFieldId'] ?? 0) === (int) $f->id) echo 'selected'; ?>>
                                            <?php echo $this->escape($f->label); ?> (<?php echo $f->name; ?> / <?php echo $f->field_type; ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Question of the division that holds the team number</small>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold" for="schedRefStudentName">Student Name Field</label>
                        <select class="form-select" id="schedRefStudentName">
                            <option value="0">— Select field —</option>
                            <?php foreach ($tournamentFieldGroups as $fg) : ?>
                                <optgroup label="<?php echo $this->escape($fg->formTitle); ?> (<?php echo $fg->relationshipType; ?>)">
                                    <?php foreach ($fg->fields as $f) : ?>
                                        <option value="<?php echo (int) $f->id; ?>"
                                            <?php if ((int) ($fieldRefs['studentNameFieldId'] ?? 0) === (int) $f->id) echo 'selected'; ?>>
                                            <?php echo $this->escape($f->label); ?> (<?php echo $f->name; ?> / <?php echo $f->field_type; ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Field from the student sub-form for student name</small>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold" for="schedRefStudentEvents">Student Events Field</label>
                        <select class="form-select" id="schedRefStudentEvents">
                            <option value="0">— Select field —</option>
                            <?php foreach ($tournamentFieldGroups as $fg) : ?>
                                <optgroup label="<?php echo $this->escape($fg->formTitle); ?> (<?php echo $fg->relationshipType; ?>)">
                                    <?php foreach ($fg->fields as $f) : ?>
                                        <option value="<?php echo (int) $f->id; ?>"
                                            <?php if ((int) ($fieldRefs['studentEventsFieldId'] ?? 0) === (int) $f->id) echo 'selected'; ?>>
                                            <?php echo $this->escape($f->label); ?> (<?php echo $f->name; ?> / <?php echo $f->field_type; ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Field from the student sub-form for event selection (checkbox)</small>
                    </div>
                </div>

                <hr>
                <h5>Block Schedule Events</h5>
                <p class="text-muted">Events with pre-assigned timeslots based on team number. Each is one of the choices of the Student Events Field above.</p>

                <div id="blockEventsContainer">
                    <?php foreach ($blockEvents as $i => $be) : ?>
                    <div class="card mb-3 block-event-entry">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <h6 class="mb-0">Block Event</h6>
                                <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-block-event-btn" title="Remove block event" aria-label="Remove block event"><span class="icon-trash" aria-hidden="true"></span></button>
                            </div>
                            <div class="row mb-2">
                                <div class="col-md-4">
                                    <label class="form-label">Full Name</label>
                                    <div class="rf-event-select">
                                        <select class="form-select be-fullName" aria-label="Full Name" data-value="<?php echo $this->escape($be['fullName'] ?? ''); ?>"></select>
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Abbreviation</label>
                                    <input type="text" class="form-control be-abbreviation" value="<?php echo $this->escape($be['abbreviation'] ?? ''); ?>">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Length (min)</label>
                                    <input type="number" class="form-control be-length" value="<?php echo (int) ($be['length'] ?? $defaultEventLength); ?>" min="1">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Passing Time (min)</label>
                                    <input type="number" class="form-control be-passingTime" value="<?php echo (int) ($be['passingTime'] ?? $defaultPassingTime); ?>" min="0">
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-12">
                                    <label class="form-label">Timeslots</label>
                                    <p class="small text-muted mb-1 be-team-summary" aria-live="polite"></p>
                                    <div class="be-timeslot-list">
                                        <?php if (!empty($be['timeslots'])) : ?>
                                            <?php foreach ($be['timeslots'] as $ts) :
                                                $tsDay = $ts['day'] ?? '';
                                                $tsTime = $ts['startTime'] ?? '';
                                            ?>
                                            <div class="timeslot-row rf-dense-row">
                                                <input type="time" class="form-control form-control-sm ts-time ts-time-input" value="<?php echo $this->escape($tsTime); ?>">
                                                <input type="text" class="form-control form-control-sm ts-teams" placeholder="Team IDs, e.g. 1-15, 22, 63-87" value="<?php echo $this->escape($ts['teams'] ?? ''); ?>">
                                                <input type="text" class="form-control form-control-sm ts-day ts-day-input" placeholder="Day (optional)" value="<?php echo $this->escape($tsDay); ?>">
                                                <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-timeslot-btn" title="Remove timeslot" aria-label="Remove timeslot"><span class="icon-trash" aria-hidden="true"></span></button>
                                            </div>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                    <div class="mt-1 d-flex gap-2">
                                        <button type="button" class="btn btn-sm rf-btn add-timeslot-btn">
                                            <span class="icon-plus" aria-hidden="true"></span> Add Timeslot
                                        </button>
                                        <button type="button" class="btn btn-sm rf-btn toggle-be-paste-btn">
                                            <span class="icon-clipboard" aria-hidden="true"></span> Paste from Spreadsheet
                                        </button>
                                    </div>
                                    <div class="be-paste-panel rf-panel mt-2 p-2 rounded regforms-hidden">
                                        <p class="small text-muted mb-1">Paste timeslots: columns are Time, Teams, Day (Teams and Day optional), tab-separated as copied from a spreadsheet.</p>
                                        <textarea class="form-control form-control-sm be-paste-input" rows="3" placeholder="09:00&#9;1-15, 22&#9;Mon"></textarea>
                                        <div class="mt-1 d-flex gap-2">
                                            <button type="button" class="btn btn-sm btn-primary be-paste-replace-btn"><span class="icon-upload" aria-hidden="true"></span> Replace</button>
                                            <button type="button" class="btn btn-sm rf-btn be-paste-append-btn"><span class="icon-plus" aria-hidden="true"></span> Append</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn btn-sm btn-primary mb-3" id="addBlockEventBtn">
                    <span class="icon-plus" aria-hidden="true"></span> Add Block Event
                </button>

                <hr>
                <h5>Paired teams</h5>
                <p class="text-muted mb-2">A school's <strong>main team</strong> and its <strong>alternate team</strong>. In the paired events ticked below, their times must follow the combinations allowed here; the Schedule Solver keeps to them, and the Schedule report flags times that break them. Team numbers are text: the teams may not have registered yet.</p>
                <div id="pairRowsContainer">
                    <?php foreach ($pairing['pairs'] as $pr) : ?>
                    <div class="pair-row rf-dense-row">
                        <input type="text" class="form-control form-control-sm solver-team-input pr-main" placeholder="Main team" aria-label="Main team" value="<?php echo $this->escape($pr['main']); ?>">
                        <input type="text" class="form-control form-control-sm solver-team-input pr-alt" placeholder="Alternate team" aria-label="Alternate team" value="<?php echo $this->escape($pr['alternate']); ?>">
                        <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-pair-row-btn" title="Remove pair" aria-label="Remove pair"><span class="icon-trash" aria-hidden="true"></span></button>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn btn-sm btn-primary mt-1 mb-3" id="addPairBtn">
                    <span class="icon-plus" aria-hidden="true"></span> Add Pair
                </button>

                <h6 class="mt-3">Paired events</h6>
                <p class="small text-muted mb-1">The Schedule questions of this form the rule applies to (a multi-phase event has one question per phase).</p>
                <div id="pairEvents" class="pair-events mb-3">
                    <?php foreach ($pairQuestions as $q) : ?>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input pair-event" id="pairEvent<?php echo (int) $q->id; ?>" value="<?php echo (int) $q->id; ?>"<?php echo in_array((int) $q->id, $pairing['fieldIds'], true) ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="pairEvent<?php echo (int) $q->id; ?>"><?php echo $this->escape($q->label); ?><?php
                            $full = trim((string) (($q->field_config ?? [])['fullName'] ?? ''));
                            echo $full !== '' && $full !== $q->label ? ' <span class="text-muted">(' . $this->escape($full) . ')</span>' : ''; ?></label>
                    </div>
                    <?php endforeach; ?>
                    <?php if (!$pairQuestions) : ?>
                        <p class="small text-muted mb-0">This form has no Schedule questions yet.</p>
                    <?php endif; ?>
                </div>

                <h6 class="mt-3">Allowed combinations</h6>
                <p class="small text-muted mb-1">Two times <em>overlap</em> when they share at least a quarter of the event. Times that start together count as the alternate team being after.</p>
                <div id="pairAllow" class="mb-3">
                    <?php foreach (['overlapAfter' => 'Overlap, alternate team after the main team', 'apartAfter' => 'No overlap, alternate team after the main team', 'overlapBefore' => 'Overlap, alternate team before the main team'] as $key => $text) : ?>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input pair-allow" id="pairAllow-<?php echo $key; ?>" value="<?php echo $key; ?>"<?php echo $pairing['allow'][$key] ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="pairAllow-<?php echo $key; ?>"><?php echo $text; ?></label>
                    </div>
                    <?php endforeach; ?>
                    <p class="small text-muted mt-1 mb-0">The first and third are the old rule (overlap, either order). Alternate before the main team without overlap is never allowed.</p>
                </div>
                <div class="form-check mb-2">
                    <input type="checkbox" class="form-check-input" id="pairCoachesMayBreak"<?php echo $pairing['coachesMayBreak'] ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="pairCoachesMayBreak">Coaches may break the pair rule (with a warning)</label>
                    <div class="small text-muted">On the self-schedule page, once the paired team has a time, times that break the rule are marked and can still be picked: the coach confirms it on submit and must then move the other team. Off: those times are greyed out. Either way the Schedule report flags every break.</div>
                </div>
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" id="pairCloserElsewhere"<?php echo $pairing['closerElsewhere'] ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="pairCloserElsewhere">Also prefer closer start times in the other self-schedule events</label>
                    <div class="small text-muted">The Schedule Solver tries to put paired teams close together in events that are not ticked above too. Paired events always prefer it.</div>
                </div>

                <hr>
                <h5>Schedule Solver</h5>
                <p class="text-muted">Used by the Schedule Solver (tournament toolbar) when it proposes a timeslot for every team and self-schedule event. Families do not see these settings.</p>

                <h6 class="mt-3">Team-number cutoffs</h6>
                <p class="small text-muted mb-1">Teams numbered up to the highest team number may not start after the latest start time (for example, young divisions that must finish early).</p>
                <div id="solverCutoffsContainer">
                    <?php foreach (array_filter(is_array($solverConfig['teamCutoffs'] ?? null) ? $solverConfig['teamCutoffs'] : [], 'is_array') as $co) : ?>
                    <div class="solver-cutoff-row rf-dense-row">
                        <input type="number" class="form-control form-control-sm solver-team-input sc-maxTeam" min="1" step="1" placeholder="Highest team number" aria-label="Highest team number" value="<?php echo $this->escape((string) ($co['maxTeamNumber'] ?? '')); ?>">
                        <input type="time" class="form-control form-control-sm ts-time-input sc-latestStart" aria-label="Latest start" value="<?php echo $this->escape((string) ($co['latestStartTime'] ?? '')); ?>">
                        <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-solver-row-btn" title="Remove cutoff rule" aria-label="Remove cutoff rule"><span class="icon-trash" aria-hidden="true"></span></button>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn btn-sm btn-primary mt-1 mb-3" id="addSolverCutoffBtn">
                    <span class="icon-plus" aria-hidden="true"></span> Add Cutoff Rule
                </button>

                </details>

                <input type="hidden" name="jform[schedule_config]" id="jform_schedule_config"
                       value="<?php echo $this->escape($this->item->schedule_config ?? ''); ?>">
            </fieldset>
        </div>
    </div>

    <?php if (!empty($this->item->id)) : ?>
    <!-- Form Builder: Field list with drag-and-drop reordering -->
    <div class="row mt-4">
        <div class="col-12">
            <fieldset class="options-form">
                <legend>Form Fields</legend>

                <div id="formFieldsList" class="form-builder-fields"
                     data-form-definition-id="<?php echo (int) $this->item->id; ?>"
                     data-token="<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>"
                     data-field-types="<?php echo $this->escape(json_encode($this->fieldTypes)); ?>">

                    <?php foreach ($this->fields as $field) : ?>
                        <div class="rf-item-row field-row card mb-2" data-field-id="<?php echo $field->id; ?>">
                            <div class="card-body">
                                <?php if (!$this->locked) : ?><span class="drag-handle" title="Drag to reorder">&#x2630;</span>
                                <input type="hidden" name="jform[field_order][]" value="<?php echo (int) $field->id; ?>"><?php endif; ?>
                                <span class="badge rf-chip rf-tag"><?php echo $this->escape($this->fieldTypes[$field->field_type]['label'] ?? $field->field_type); ?></span>
                                <strong class="rf-item-title"><?php echo $this->escape($field->label); ?></strong>
                                <?php if ($field->required) : ?>
                                    <span class="badge rf-chip rf-tag">Required</span>
                                <?php endif; ?>
                                <?php if (isset($this->showRules[$field->id])) : $rule = $this->showRules[$field->id]; ?>
                                    <?php if ($rule['problem'] !== null) : ?>
                                        <span class="badge rf-chip rf-error rf-rule-chip" title="<?php echo $this->escape($rule['problem']); ?>">Rule broken</span>
                                    <?php else : ?>
                                        <span class="badge rf-chip rf-tag rf-rule-chip" title="<?php echo $this->escape($rule['text']); ?>">Conditional</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if (isset($this->fills[$field->id])) : $fill = $this->fills[$field->id]; ?>
                                    <?php if ($fill['problem'] !== null) : ?>
                                        <span class="badge rf-chip rf-error rf-fill-chip" title="<?php echo $this->escape($fill['problem']); ?>">Fill broken</span>
                                    <?php else : ?>
                                        <span class="badge rf-chip rf-tag rf-fill-chip" title="<?php echo $this->escape($fill['text']); ?>"><?php echo $this->escape($fill['chip']); ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <a href="<?php echo Route::_('index.php?option=com_regforms&task=formfield.edit&id=' . $field->id . '&form_definition_id=' . $this->item->id); ?>"
                                   class="btn btn-sm rf-btn rf-icon-btn" <?php echo $viewOrEdit('field'); ?></a>
                                <?php if (!$this->locked) : ?>
                                <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn field-delete-btn"
                                        data-field-id="<?php echo $field->id; ?>" title="Delete field" aria-label="Delete field"><span class="icon-trash" aria-hidden="true"></span></button>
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
                        Add Field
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
                <legend>Email Templates</legend>

                <?php if (empty($this->emailTemplates)) : ?>
                    <div class="alert alert-info">No email templates configured.</div>
                <?php else : ?>
                    <div id="emailTemplatesList">
                        <?php foreach ($this->emailTemplates as $et) : ?>
                            <div class="rf-item-row email-template-row card mb-2" data-template-id="<?php echo (int) $et->id; ?>">
                                <div class="card-body">
                                    <span class="badge rf-chip rf-tag"><?php echo $this->escape($eventLabels[$et->event] ?? $et->event); ?></span>
                                    <strong class="rf-item-title"><?php echo $this->escape($et->subject); ?></strong>
                                    <?php if ($et->enabled) : ?>
                                        <span class="badge rf-chip rf-done">Enabled</span>
                                    <?php else : ?>
                                        <span class="badge rf-chip rf-neutral">Disabled</span>
                                    <?php endif; ?>
                                    <a href="<?php echo Route::_('index.php?option=com_regforms&task=emailtemplate.edit&id=' . $et->id); ?>"
                                       class="btn btn-sm rf-btn rf-icon-btn" <?php echo $viewOrEdit('email template'); ?></a>
                                    <?php if (!$this->locked) : ?>
                                    <button type="button" class="btn btn-sm rf-btn email-template-duplicate-btn"
                                            data-template-id="<?php echo $et->id; ?>">Duplicate</button>
                                    <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn email-template-delete-btn"
                                            data-template-id="<?php echo $et->id; ?>" title="Delete email template" aria-label="Delete email template"><span class="icon-trash" aria-hidden="true"></span></button>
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
                        Add Email Template
                    </a>
                </div>
                <?php endif; ?>
            </fieldset>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($this->locked) : ?></fieldset><?php endif; ?>
    <?php echo $this->form->renderField('id'); ?>
    <?php echo $this->form->renderField('tournament_id'); ?>
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>

