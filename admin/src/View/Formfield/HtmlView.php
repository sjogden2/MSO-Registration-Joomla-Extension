<?php

namespace Joomla\Component\Regforms\Administrator\View\Formfield;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Model\FormfieldModel;
use Joomla\Component\Regforms\Administrator\Service\DefinitionSnapshot;
use Joomla\Component\Regforms\Administrator\Service\ScheduleEvents;
use Joomla\Component\Regforms\Administrator\Service\DependencyCheck;
use Joomla\Component\Regforms\Administrator\Service\WriteBackWarnings;
use Joomla\Component\Regforms\Site\Service\FillFrom;
use Joomla\Component\Regforms\Site\Service\ScriptText;
use Joomla\Component\Regforms\Site\Service\SharedSlots;
use Joomla\Component\Regforms\Site\Service\ShowRules;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseInterface;
use Joomla\Component\Regforms\Site\Service\MultiColumn;

class HtmlView extends BaseHtmlView
{
    /** Hidden tournament: read-only, Close only (RegformsHelper::lockEditor). */
    public bool $locked = false;

    protected $item;
    protected $form;
    protected $fieldTypes;
    protected $formDefinitionId;

    /** The language strings media/js/formfield-editor.js and multi-column-editor.js build with. */
    private const SCRIPT_KEYS = [
        'COM_REGFORMS_MC_N_ROWS',
        'COM_REGFORMS_MC_N_ROWS_1',
        'COM_REGFORMS_MC_CODE_PLACEHOLDER',
        'COM_REGFORMS_Q_SCHED_PASSING',
        'COM_REGFORMS_MC_CELL',
        'COM_REGFORMS_MC_COLUMN_CODE',
        'COM_REGFORMS_MC_COLUMN_LABEL',
        'COM_REGFORMS_MC_COLUMN_N',
        'COM_REGFORMS_MC_KEY',
        'COM_REGFORMS_MC_KEY_TITLE',
        'COM_REGFORMS_MC_LIMIT',
        'COM_REGFORMS_MC_LIMIT_TITLE',
        'COM_REGFORMS_MC_NO_LABEL',
        'COM_REGFORMS_MC_PASTE_HELP',
        'COM_REGFORMS_MC_PASTE_HELP_ONE',
        'COM_REGFORMS_MC_PASTE_TOO_MANY',
        'COM_REGFORMS_MC_PASTE_TOO_MANY_1',
        'COM_REGFORMS_MC_REMOVE_COLUMN',
        'COM_REGFORMS_MC_REMOVE_COLUMN_CONFIRM',
        'COM_REGFORMS_MC_REMOVE_COLUMN_CONFIRM_1',
        'COM_REGFORMS_MC_REMOVE_COLUMN_TITLE',
        'COM_REGFORMS_MC_LAST_COLUMN',
        'COM_REGFORMS_MC_LAST_COLUMN_TITLE',
        'COM_REGFORMS_MC_REMOVE_ROW',
        'COM_REGFORMS_FD_BE_PASSING',
        'COM_REGFORMS_FD_PASTE_REPLACE',
        'COM_REGFORMS_Q_COND_CHOOSE_FIRST',
        'COM_REGFORMS_Q_COND_COLUMN_GONE',
        'COM_REGFORMS_Q_COND_COLUMN_GONE_TITLE',
        'COM_REGFORMS_Q_COND_ERR_COLUMN',
        'COM_REGFORMS_Q_COND_ERR_COLUMN_GONE',
        'COM_REGFORMS_Q_COND_ERR_NOT_A_CHOICE',
        'COM_REGFORMS_Q_COND_ERR_NOT_IN_COLUMN',
        'COM_REGFORMS_Q_COND_ERR_OP',
        'COM_REGFORMS_Q_COND_ERR_SOURCE',
        'COM_REGFORMS_Q_COND_ERR_VALUE',
        'COM_REGFORMS_Q_COND_NONE',
        'COM_REGFORMS_Q_COND_NONE_EMPTY',
        'COM_REGFORMS_Q_COND_NOT_A_CHOICE',
        'COM_REGFORMS_Q_COND_NOT_IN_COLUMN',
        'COM_REGFORMS_Q_COND_OP_MISFIT',
        'COM_REGFORMS_Q_COND_SELECT_CHOICE',
        'COM_REGFORMS_Q_COND_SELECT_COLUMN',
        'COM_REGFORMS_Q_COND_SOURCE_GONE',
        'COM_REGFORMS_Q_COND_SOURCE_GONE_TITLE',
        'COM_REGFORMS_Q_MODE_DISPLAY_DESC',
        'COM_REGFORMS_Q_MODE_START_DESC',
        'COM_REGFORMS_Q_MODE_WRITEBACK_DESC',
        'COM_REGFORMS_Q_NOT_AVAILABLE',
        'COM_REGFORMS_Q_NOT_A_CHOICE',
        'COM_REGFORMS_Q_NOT_A_CHOICE_TITLE',
        'COM_REGFORMS_Q_OPTION_LIMIT',
        'COM_REGFORMS_Q_OPTION_TEXT',
        'COM_REGFORMS_Q_PREFILL_ERR_COLUMNS',
        'COM_REGFORMS_Q_PREFILL_ERR_SOURCE',
        'COM_REGFORMS_Q_PREFILL_MISSING_CHOICES',
        'COM_REGFORMS_Q_PREFILL_NONE',
        'COM_REGFORMS_Q_PREFILL_NONE_EMPTY',
        'COM_REGFORMS_Q_PREFILL_SOURCE_GONE',
        'COM_REGFORMS_Q_PREFILL_SOURCE_GONE_TITLE',
        'COM_REGFORMS_Q_REMOVE_OPTION',
        'COM_REGFORMS_Q_REPLACE_N',
        'COM_REGFORMS_Q_REPLACE_N_1',
        'COM_REGFORMS_Q_REPLACE_WARNING',
        'COM_REGFORMS_Q_REPLACE_WARNING_1',
        'COM_REGFORMS_Q_SCHED_FULL_NAME',
        'COM_REGFORMS_Q_SHARED_ADD',
        'COM_REGFORMS_Q_SHARED_NONE',
        'COM_REGFORMS_Q_SHARED_NOTE',
        'COM_REGFORMS_Q_SHARED_REMOVE',
        'COM_REGFORMS_Q_SHARED_REMOVE_LABEL',
        'COM_REGFORMS_TREE_DRAG',
        'JCANCEL',
        'JCLOSE',
    ];

    public function display($tpl = null): void
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');
        $this->fieldTypes = FormfieldModel::getFieldTypes();
        $this->typeList();

        $this->formDefinitionId = $this->item->form_definition_id
            ?? Factory::getApplication()->getInput()->getInt('form_definition_id', 0);
        $this->locked = RegformsHelper::lockEditor($this->form, TournamentLock::tournamentOf(Factory::getContainer()->get(DatabaseInterface::class), 'form', (int) $this->formDefinitionId));

        $this->addToolbar();

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin');
        $wa->useScript('com_regforms.formfield-editor');
        ScriptText::register('multi-column');
        RegformsHelper::useDirtyForm($this->getDocument(), 'formfield', 'formfields.saveImpact');
        foreach ([...self::SCRIPT_KEYS, ...ScheduleEvents::SCRIPT_KEYS] as $key) {
            Text::script($key);
        }

        // Option capacity limits, keyed by option text (media/js/formfield-editor.js)
        $config = $this->item->field_config ?? null;
        $config = is_string($config) ? json_decode($config, true) : (array) $config;
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->getDocument()->addScriptOptions('com_regforms.formfield', [
            'optionLimits' => (object) ($config['optionLimits'] ?? []),
            'noAnswerTypes' => FormfieldModel::NO_ANSWER_TYPES,
            // SCHEDULE "Full Event Name" (N9): choices of the form's Student Events Field; null = none set
            'scheduleEvents' => ScheduleEvents::eventsField($db, ScheduleEvents::configOfForm($db, (int) $this->formDefinitionId)),
            // Show only when (#6): the stored rule and the questions it may depend on
            'showRule' => self::showRuleData($db, (int) $this->formDefinitionId, (int) ($this->item->id ?? 0), $config['showWhen'] ?? null),
            // Fill from (#79): the stored setting and the questions of the earlier forms
            'fillFrom' => self::fillFromData($db, (int) $this->formDefinitionId, is_array($config) ? $config : []),
            // Shared timeslots (Phase 13c): the questions it shares with and those it may
            'sharedSlots' => self::sharedSlotsData($db, (int) $this->formDefinitionId, (int) ($this->item->id ?? 0), is_array($config) ? $config : []),
        ]);

        parent::display($tpl);
    }

    /**
     * The "Show only when" picker: the choice questions of this form and of the forms above it, grouped by form,
     * without the ones whose own rule depends on this question; the stored rule (kept even when it no longer fits, so the editor can flag it); why the question
     * cannot have a rule (a field the schedule needs), if so.
     */
    private static function showRuleData(DatabaseInterface $db, int $formId, int $fieldId, mixed $rule): array
    {
        $check = DependencyCheck::load($db, DefinitionSnapshot::tournamentOfForm($db, $formId));
        $sources = [];
        foreach (array_merge([$formId], $check->ancestors($formId)) as $fid) {
            foreach ($check->fields as $id => $f) {
                // Any question of this form (N26), except one whose own rule depends on this one (a cycle)
                if ($f['form'] === $fid && $id !== $fieldId && !$check->dependsOn($id, $fieldId) && ShowRules::opsFor($f['type'])) {
                    $sources[] = ['id' => $id, 'label' => $f['label'], 'form' => $check->forms[$fid]['title'] ?? '',
                        'type' => $f['type'], 'ops' => ShowRules::opsFor($f['type']), 'options' => $check->choicesOf($id)]
                        // A multi-column question: the rule picks one of its columns, then one of that column's values
                        + ($f['table'] !== null ? ['columns' => array_map(fn ($c) => ['id' => $c['id'], 'label' => $c['label'],
                            'values' => MultiColumn::columnValues($f['table'], $c['id'])], $f['table']['columns'])] : []);
                }
            }
        }
        $blocked = isset($check->scheduleRefs[$fieldId]) ? Text::sprintf('COM_REGFORMS_Q_COND_BLOCKED', $check->scheduleRefs[$fieldId]) : null;

        return ['rule' => is_array($rule) ? $rule : null, 'sources' => $sources, 'ops' => ShowRules::opNames(), 'blocked' => $blocked];
    }

    /**
     * The "Fill from" picker: the questions with answers on the earlier forms (DependencyCheck::earlierForms), grouped by
     * form, nearest first, as "Label (code / type)" with their type and choices (the editor offers those of the question's
     * own type and warns about choices it lacks); the stored setting (kept even when it no longer fits, so the editor can
     * flag it); the modes.
     */
    private static function fillFromData(DatabaseInterface $db, int $formId, array $config): array
    {
        $check = DependencyCheck::load($db, DefinitionSnapshot::tournamentOfForm($db, $formId));
        $earlier = $check->earlierForms($formId);
        $codes = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'name']))
            ->from($db->quoteName('#__regforms_form_fields'))
            ->whereIn($db->quoteName('form_definition_id'), $earlier ?: [0]))->loadAssocList('id', 'name') ?: [];
        $sources = [];
        foreach ($earlier as $fid) {
            foreach ($check->fields as $id => $f) {
                if ($f['form'] === $fid && DependencyCheck::hasAnswers($f['type'])) {
                    // oneCopy: itself Display only or Write back (offered for Starting value only)
                    $sources[] = ['id' => $id, 'form' => $check->formTitle($fid), 'type' => $f['type'], 'options' => $check->choicesOf($id),
                        'oneCopy' => FillFrom::isOneCopy($f['fill']), 'label' => $f['label'],
                        // A multi-column question: its column codes and key column's code (Fill from needs the same, 13b step 5c)
                        'columns' => $f['table'] !== null ? ['codes' => array_column($f['table']['columns'], 'code'),
                            'key' => MultiColumn::column($f['table'], (int) $f['table']['key'])['code'] ?? null] : null,
                        // The code tells apart two questions with the same label (e.g. on two Conditional paths); the type always matches
                        'text' => $f['label'] . ' (' . ($codes[$id] ?? '') . ')'];
                }
            }
        }
        $fill = FillFrom::of($config) ?? (array_key_exists('fillFrom', $config) ? ['fieldId' => 0, 'mode' => 'start'] : null);

        // Write back to an email that receives emails, or to the Team number field (#80, decision 5): warned, not refused
        $warnings = (new WriteBackWarnings($db, DefinitionSnapshot::tournamentOfForm($db, $formId)))->sources($formId);

        return ['fill' => $fill, 'sources' => $sources, 'modes' => FillFrom::modeNames(), 'warnings' => (object) $warnings];
    }

    /**
     * The "Shared timeslots" list: the questions this one shares with (a stored one that no longer qualifies is kept,
     * flagged), and the schedule questions of other self-schedule forms with Single Timeslot Selection it may add, each
     * with its division (the editor offers one per division) and whether it already shares with others (not offered:
     * it leaves that list first). Blocked when this form cannot share timeslots.
     */
    private static function sharedSlotsData(DatabaseInterface $db, int $formId, int $fieldId, array $config): array
    {
        ['forms' => $forms, 'fields' => $fields] = SharedSlots::snapshot($db, DefinitionSnapshot::tournamentOfForm($db, $formId));
        $mine = SharedSlots::group($fieldId, $fields[$fieldId]['config'] ?? []);
        $members = [];
        foreach (SharedSlots::of($config) as $id) {
            $f = $fields[$id] ?? null;
            $missing = $f === null || $f['type'] !== 'SCHEDULE' || empty($forms[$f['form']]['single']);
            // The save's own words for it (the editor blocks Save with them), as if this form could share
            $asSingle = $forms;
            $asSingle[$formId] = ['single' => true] + ($forms[$formId] ?? ['title' => '', 'parent' => 0, 'relationship' => '']);
            $members[] = ['id' => $id, 'text' => SharedSlots::name($id, $fields, $forms), 'division' => $f ? SharedSlots::division($f['form'], $forms) : 0,
                'problem' => $missing ? (SharedSlots::problems($fieldId, $formId, [$id], $fields, $asSingle)[0] ?? null) : null];
        }
        $candidates = [];
        foreach ($fields as $id => $f) {
            if ($id === $fieldId || $f['form'] === $formId || empty($forms[$f['form']]['single'])) {
                continue;
            }
            $others = array_diff(SharedSlots::group($id, $f['config']), $mine, [$id]);
            $candidates[] = ['id' => $id, 'form' => $forms[$f['form']]['title'], 'text' => SharedSlots::name($id, $fields, $forms),
                'division' => SharedSlots::division($f['form'], $forms), 'busy' => (bool) $others];
        }

        // In the order of the forms (the tournament's form list), then of the questions
        $formOrder = array_flip(array_keys($forms));
        usort($candidates, fn ($a, $b) => $formOrder[$fields[$a['id']]['form']] <=> $formOrder[$fields[$b['id']]['form']]);

        return ['members' => $members, 'candidates' => $candidates, 'division' => SharedSlots::division($formId, $forms),
            'blocked' => empty($forms[$formId]['single']) ? SharedSlots::formProblem((string) ($forms[$formId]['title'] ?? '')) : null];
    }

    /**
     * The Question Type list in groups (P27, FormfieldModel::GROUPS). A stored type that is no longer offered (Rating)
     * stays selected, named as stored, so the editor shows it; saving it is refused (FormfieldTable).
     */
    private function typeList(): void
    {
        $xml = new \SimpleXMLElement('<field name="field_type" type="groupedlist" label="COM_REGFORMS_FIELD_TYPE" required="true" default="TEXT"/>');
        foreach (FormfieldModel::GROUPS as $groupKey => $types) {
            $group = $xml->addChild('group');
            $group->addAttribute('label', Text::_($groupKey));
            foreach ($types as $type) {
                $group->addChild('option', htmlspecialchars($this->fieldTypes[$type]['label']))->addAttribute('value', $type);
            }
        }
        $stored = (string) ($this->item->field_type ?? '');
        if ($stored !== '' && !isset($this->fieldTypes[$stored])) {
            $xml->addChild('option', htmlspecialchars(Text::sprintf('COM_REGFORMS_TYPE_GONE', $stored)))->addAttribute('value', $stored);
        }
        $this->form->setField($xml, null, true, 'details');
    }

    protected function addToolbar(): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);

        $isNew = empty($this->item->id);
        $title = $isNew ? Text::_('COM_REGFORMS_FORMFIELD_NEW') : Text::_('COM_REGFORMS_FORMFIELD_EDIT');

        ToolbarHelper::title($title, 'list');
        if ($this->locked) {
            ToolbarHelper::cancel('formfield.cancel', 'JTOOLBAR_CLOSE');
            return;
        }
        ToolbarHelper::apply('formfield.apply');
        ToolbarHelper::save('formfield.save');
        ToolbarHelper::cancel('formfield.cancel', 'JTOOLBAR_CLOSE');   // P5: Close everywhere
    }
}
