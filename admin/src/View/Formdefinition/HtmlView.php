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
use Joomla\Component\Regforms\Administrator\Service\ShowRuleCheck;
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

    /** Show rules (#6): field id => ['text' => 'Shown when …', 'problem' => message|null] */
    public array $showRules = [];

    /** The "Conditional" chip of each question with a rule: its wording, and what is wrong with it. */
    private static function showRuleChips(int $tournamentId, int $formId): array
    {
        $check = ShowRuleCheck::load(Factory::getContainer()->get(DatabaseInterface::class), $tournamentId);
        $problems = [];
        foreach ($check->problems() as $p) {
            $problems[$p['field']] ??= $p['message'];
        }
        $out = [];
        foreach ($check->fields as $id => $f) {
            if ($f['form'] !== $formId || empty($f['showWhen'])) {
                continue;
            }
            $rule = ShowRules::rule(['showWhen' => $f['showWhen']]);
            $source = $rule ? ($check->fields[$rule['fieldId']]['label'] ?? null) : null;
            $out[$id] = [
                'text' => $rule && $source !== null ? ShowRules::describe($rule, $source) : 'Shown only for some answers',
                'problem' => $problems[$id] ?? null,
            ];
        }

        return $out;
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

        if (!empty($this->item->id)) {
            $this->fields = $model->getFields($this->item->id);
            $this->showRules = self::showRuleChips((int) $tournamentId, (int) $this->item->id);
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
