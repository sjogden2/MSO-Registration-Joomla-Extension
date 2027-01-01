<?php

namespace Joomla\Component\Regforms\Administrator\View\Formdefinition;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Model\FormfieldModel;
use Joomla\Component\Regforms\Administrator\Service\DependencyCheck;
use Joomla\Component\Regforms\Administrator\Service\FormRoles;
use Joomla\Component\Regforms\Administrator\Service\FormStructure;
use Joomla\Component\Regforms\Administrator\Service\ScheduleEvents;
use Joomla\Component\Regforms\Administrator\Service\SolverConfig;
use Joomla\Component\Regforms\Site\Service\FillFrom;
use Joomla\Component\Regforms\Site\Service\ScriptText;
use Joomla\Component\Regforms\Site\Service\ShowRules;
use Joomla\Database\DatabaseInterface;

class HtmlView extends BaseHtmlView
{
    /** Hidden tournament: read-only, Close only (RegformsHelper::lockEditor). */
    public bool $locked = false;

    public $item;
    public $form;
    public $fields;
    public $emailTemplates;
    public $fieldTypes;
    public $tournamentFields;

    /** P11/P12: every form's role (FormRoles), this form's role, the forms it can be attached to (not itself nor a form
     *  below it), whether its Form Type is fixed, and its [questions, attached forms] counts (FormStructure). */
    public array $roles = [];
    public string $role = 'division';
    public array $attachOptions = [];
    public bool $typeFixed = false;
    public array $structureCounts = [0, 0];

    /** A new form from an Add-menu preset (N51): FormdefinitionModel::presetDefaults(), else null. */
    public ?array $preset = null;

    /** Show rules (#6): field id => ['text' => 'Shown when …', 'problem' => message|null] */
    public array $showRules = [];

    /** Fill from (#79): field id => ['chip' => 'Fill from <form>', 'text' => 'Starting value from …', 'problem' => message|null] */
    public array $fills = [];

    /**
     * The chips of the questions that depend on another: "Conditional" with the rule's wording, "Fill from <form>" with
     * the question it fills from, each with what is wrong with it. Returns [showRules, fills].
     */
    private static function dependencyChips(int $tournamentId, int $formId): array
    {
        $check = DependencyCheck::load(Factory::getContainer()->get(DatabaseInterface::class), $tournamentId);
        $problems = [];
        foreach ($check->problems() as $p) {
            $problems[$p['kind']][$p['field']] ??= $p['message'];
        }
        $rules = $sources = [];
        foreach ($check->fields as $id => $f) {
            if ($f['form'] !== $formId) {
                continue;
            }
            if (!empty($f['showWhen'])) {
                $rule = ShowRules::rule(['showWhen' => $f['showWhen']]);
                $source = $rule ? $check->ruleSourceLabel($rule) : null;
                $rules[$id] = [
                    'text' => $rule && $source !== null ? ShowRules::describe($rule, $source) : Text::_('COM_REGFORMS_RULE_SOME_ANSWERS'),
                    'problem' => $problems['rule'][$id] ?? null,
                ];
            }
            if ($f['fill'] !== null) {
                $source = $check->fields[$f['fill']['fieldId']] ?? null;
                $sources[$id] = [
                    'chip' => $source ? Text::sprintf('COM_REGFORMS_FD_CHIP_PREFILL', $check->formTitle($source['form'])) : '',
                    'text' => $source ? Text::sprintf('COM_REGFORMS_FD_PREFILL_FROM', FillFrom::modeNames()[$f['fill']['mode']] ?? $f['fill']['mode'], $source['label'], $check->formTitle($source['form'])) : '',
                    'problem' => $problems['fill'][$id] ?? null,
                ];
            }
        }

        return [$rules, $sources];
    }

    public function display($tpl = null): void
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');
        $this->fieldTypes = FormfieldModel::getFieldTypes();

        $model = $this->getModel();
        $tournamentId = $this->item->tournament_id
            ?? Factory::getApplication()->getInput()->getInt('tournament_id', 0);

        $this->tournamentFields = $model->getAllTournamentFields($tournamentId);
        $this->locked = RegformsHelper::lockEditor($this->form, (int) $tournamentId);

        // P11/P12: roles, the forms this one can be attached to, a fixed Form Type
        $allForms = $model->getOtherFormDefinitions((int) $tournamentId);
        $this->roles = FormRoles::of($allForms);
        if (!empty($this->item->id)) {
            $structure = FormStructure::load(Factory::getContainer()->get(DatabaseInterface::class), (int) $this->item->id);
            $below = array_flip($structure->descendants());
            $this->attachOptions = array_values(array_filter($allForms, fn ($f) => (int) $f->id !== (int) $this->item->id && !isset($below[(int) $f->id])));
            $this->typeFixed = $structure->typeFixed();
            $this->structureCounts = $structure->counts();
            $this->role = $this->roles[(int) $this->item->id] ?? (string) $this->item->relationship_type;
        } else {
            $this->attachOptions = $allForms;
        }

        if (!empty($this->item->id)) {
            $this->fields = $model->getFields($this->item->id);
            [$this->showRules, $this->fills] = self::dependencyChips((int) $tournamentId, (int) $this->item->id);
            $this->emailTemplates = $model->getEmailTemplates($this->item->id);
        } else {
            $this->fields = [];
            $this->emailTemplates = [];

            // For new items, apply URL params so the template can use them for initial state
            $input = Factory::getApplication()->getInput();
            $rt = $input->getString('relationship_type', '');
            if ($rt) {
                $this->item->relationship_type = $rt;
            }
            // An Add-menu preset (N51): its starting values, and a line saying so
            if ($this->preset = $model->presetDefaults()) {
                $this->item->relationship_type = $this->preset['relationship_type'];
                $this->item->title = $this->preset['title'];
                $this->item->schedule_config = $this->preset['schedule_config'];
            }
            $parentId = $input->getInt('parent_form_id', 0);
            if ($parentId) {
                $this->item->parent_form_id = $parentId;
            }
        }

        $this->addToolbar();

        $wa = $this->getDocument()->getWebAssetManager();
        $wa->useScript('com_regforms.form-definition-editor');
        ScriptText::register('team-list', 'form-definition-editor');

        $this->getDocument()->addScriptOptions('com_regforms', [
            'baseUrl' => 'index.php?option=com_regforms',
        ]);
        // Block-event counts (U12): who registered for what, read once per load and when the field refs change
        $this->getDocument()->addScriptOptions('com_regforms.formdefinition', [
            'teamRegistrationsUrl' => empty($this->item->id) ? '' : 'index.php?option=com_regforms&task=formdefinitions.teamRegistrations&format=json&form_id='
                . (int) $this->item->id . '&' . Session::getFormToken() . '=1',
            // Block-event names (N9): the choices of whichever field is selected as Student Events Field
            'eventOptions' => (object) $model->getChoiceFieldOptions((int) $tournamentId),
            // Phase 13b step 4: the rows of multi-column questions, to pick teams from when one is the Team Number Field
            'teamRows' => (object) $model->getTeamRows((int) $tournamentId),
        ]);

        $this->getDocument()->getWebAssetManager()->useStyle('com_regforms.admin');
        foreach (['COM_REGFORMS_FD_VARIANT_SINGLE_SHORT', 'COM_REGFORMS_FD_VARIANT_AVAIL_SHORT', 'COM_REGFORMS_FD_SUMMARY_REFS',
            'COM_REGFORMS_FD_N_BLOCK_EVENTS', 'COM_REGFORMS_FD_N_BLOCK_EVENTS_1', 'COM_REGFORMS_FD_N_BLOCK_EVENTS_0',
            'COM_REGFORMS_FD_JS_CHECK_TEAMS', 'COM_REGFORMS_FD_JS_N_OF_M', 'COM_REGFORMS_FD_JS_N_OF_M_TITLE', 'COM_REGFORMS_FD_JS_NOT_REGISTERED',
            'COM_REGFORMS_FD_JS_N_TEAMS', 'COM_REGFORMS_FD_JS_N_TEAMS_1', 'COM_REGFORMS_FD_JS_LISTED', 'COM_REGFORMS_FD_JS_AND_MORE',
            'COM_REGFORMS_FD_JS_SUMMARY', 'COM_REGFORMS_FD_JS_UNLISTED', 'COM_REGFORMS_FD_JS_DRAFT_TEST', 'COM_REGFORMS_FD_JS_N_LISTED',
            'COM_REGFORMS_FD_JS_NOT_SHOWN', 'COM_REGFORMS_FD_JS_ALSO_IN', 'COM_REGFORMS_FD_JS_NOT_A_ROW', 'COM_REGFORMS_FD_JS_NOT_A_ROW_TITLE',
            'COM_REGFORMS_FD_PICK_TEAMS', 'COM_REGFORMS_FD_PICK_DESC', 'COM_REGFORMS_FD_PICK_UNUSABLE', 'COM_REGFORMS_FD_PICK_OK', 'JCANCEL', 'JCLOSE',
            // Deleting a question or an email template (media/js/form-builder.js, P48)
            'COM_REGFORMS_DELETE_QUESTION_TITLE', 'COM_REGFORMS_DELETE_QUESTION_ANSWERS', 'COM_REGFORMS_DELETE_QUESTION_ANSWERS_1',
            'COM_REGFORMS_DELETE_QUESTION_ANSWERS_0', 'COM_REGFORMS_DELETE_QUESTION_REFERENCES', 'COM_REGFORMS_DELETE_QUESTION_OK',
            'COM_REGFORMS_DELETE_AT_ONCE', 'COM_REGFORMS_DELETE_TEMPLATE_TITLE', 'COM_REGFORMS_DELETE_TEMPLATE_TEXT',
            'COM_REGFORMS_DELETE_TEMPLATE_OK', ...ScheduleEvents::SCRIPT_KEYS, ...SolverConfig::SCRIPT_KEYS] as $key) {
            Text::script($key);
        }
        RegformsHelper::useDirtyForm($this->getDocument(), 'formdefinition', 'formdefinitions.saveImpact');
        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);

        $isNew = empty($this->item->id);
        $title = $isNew ? Text::_('COM_REGFORMS_FORMDEFINITION_NEW') : Text::_('COM_REGFORMS_FORMDEFINITION_EDIT');

        ToolbarHelper::title($title, 'list');
        if ($this->locked) {
            ToolbarHelper::cancel('formdefinition.cancel', 'JTOOLBAR_CLOSE');
            return;
        }
        ToolbarHelper::apply('formdefinition.apply');
        ToolbarHelper::save('formdefinition.save');
        ToolbarHelper::cancel('formdefinition.cancel', 'JTOOLBAR_CLOSE');   // P5: Close everywhere
    }
}
