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
use Joomla\Component\Regforms\Site\Service\FillFrom;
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
    public $otherFormDefs;
    public $tournamentFields;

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
                    'text' => $rule && $source !== null ? ShowRules::describe($rule, $source) : 'Shown only for some answers',
                    'problem' => $problems['rule'][$id] ?? null,
                ];
            }
            if ($f['fill'] !== null) {
                $source = $check->fields[$f['fill']['fieldId']] ?? null;
                $sources[$id] = [
                    'chip' => $source ? 'Fill from ' . $check->formTitle($source['form']) : '',
                    'text' => $source ? (FillFrom::MODES[$f['fill']['mode']] ?? $f['fill']['mode']) . ' from "' . $source['label'] . '" (' . $check->formTitle($source['form']) . ')' : '',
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
        // N41: who reads what (a sub-form's description is not shown; the editor swaps the chip when the type changes)
        RegformsHelper::audienceLabel($this->form, 'display_title', RegformsHelper::AUDIENCE_FAMILIES);
        RegformsHelper::audienceLabel($this->form, 'description', $this->form->getValue('relationship_type') === 'sub_form'
            ? RegformsHelper::AUDIENCE_NONE : RegformsHelper::AUDIENCE_FAMILIES);
        foreach (['COM_REGFORMS_AUDIENCE_FAMILIES', 'COM_REGFORMS_AUDIENCE_NONE', 'COM_REGFORMS_AUDIENCE_NONE_DESC'] as $key) {
            Text::script($key);
        }

        $model = $this->getModel();
        $tournamentId = $this->item->tournament_id
            ?? Factory::getApplication()->getInput()->getInt('tournament_id', 0);

        $this->tournamentFields = $model->getAllTournamentFields($tournamentId);
        $this->locked = RegformsHelper::lockEditor($this->form, (int) $tournamentId);

        if (!empty($this->item->id)) {
            $this->fields = $model->getFields($this->item->id);
            [$this->showRules, $this->fills] = self::dependencyChips((int) $tournamentId, (int) $this->item->id);
            $this->emailTemplates = $model->getEmailTemplates($this->item->id);
            $this->otherFormDefs = $model->getOtherFormDefinitions($tournamentId, $this->item->id);
        } else {
            $this->fields = [];
            $this->emailTemplates = [];
            $this->otherFormDefs = $model->getOtherFormDefinitions($tournamentId);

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
        ToolbarHelper::cancel('formdefinition.cancel');
    }
}
