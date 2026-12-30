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

    public function display($tpl = null): void
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');
        $this->fieldTypes = FormfieldModel::getFieldTypes();
        RegformsHelper::audienceLabel($this->form, 'help_text', RegformsHelper::AUDIENCE_FAMILIES);   // N41

        $this->formDefinitionId = $this->item->form_definition_id
            ?? Factory::getApplication()->getInput()->getInt('form_definition_id', 0);
        $this->locked = RegformsHelper::lockEditor($this->form, TournamentLock::tournamentOf(Factory::getContainer()->get(DatabaseInterface::class), 'form', (int) $this->formDefinitionId));

        $this->addToolbar();

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin');
        $wa->useScript('com_regforms.formfield-editor');
        RegformsHelper::useDirtyForm($this->getDocument(), 'formfield', 'formfields.saveImpact');

        // Option capacity limits, keyed by option text (media/js/formfield-editor.js)
        $config = $this->item->field_config ?? null;
        $config = is_string($config) ? json_decode($config, true) : (array) $config;
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->getDocument()->addScriptOptions('com_regforms.formfield', [
            'optionLimits' => (object) ($config['optionLimits'] ?? []),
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
        $blocked = isset($check->scheduleRefs[$fieldId])
            ? 'This question is the schedule\'s ' . $check->scheduleRefs[$fieldId] . ', which every team needs, so it cannot be shown only for some answers.'
            : null;

        return ['rule' => is_array($rule) ? $rule : null, 'sources' => $sources, 'ops' => ShowRules::OPS, 'blocked' => $blocked];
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
        $types = FormfieldModel::getFieldTypes();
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
                        'text' => $f['label'] . ' (' . ($codes[$id] ?? '') . ' / ' . ($types[$f['type']]['label'] ?? $f['type']) . ')'];
                }
            }
        }
        $fill = FillFrom::of($config) ?? (array_key_exists('fillFrom', $config) ? ['fieldId' => 0, 'mode' => 'start'] : null);

        // Write back to an email that receives emails, or to the Team number field (#80, decision 5): warned, not refused
        $warnings = (new WriteBackWarnings($db, DefinitionSnapshot::tournamentOfForm($db, $formId)))->sources($formId);

        return ['fill' => $fill, 'sources' => $sources, 'modes' => FillFrom::MODES, 'warnings' => (object) $warnings];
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
        ToolbarHelper::cancel('formfield.cancel');
    }
}
