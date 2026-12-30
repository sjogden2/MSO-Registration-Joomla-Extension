<?php

namespace Joomla\Component\Regforms\Administrator\View\Tournament;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Service\FormRoles;
use Joomla\Component\Regforms\Administrator\Service\SetupCheck;
use Joomla\Database\DatabaseInterface;

class HtmlView extends BaseHtmlView
{
    public $item;
    public $form;
    public $formDefinitions;
    public $formTree;
    /** Hidden tournament: read-only except Status (RegformsHelper::lockEditor). */
    public bool $locked = false;

    /** N51: each form's role (FormRoles), its question and email counts, and the setup check (shown, ignored, on). */
    public array $roles = [];
    public array $counts = [];
    public array $setupWarnings = [];
    public array $setupIgnored = [];
    public bool $setupCheckOn = true;

    public function display($tpl = null): void
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');
        RegformsHelper::audienceLabel($this->form, 'description', RegformsHelper::AUDIENCE_ADMIN);   // N41: never shown on the site
        $this->locked = !empty($this->item->id) && RegformsHelper::lockEditor($this->form, (int) $this->item->id, ['status']);
        // N27: a draft's public page needs a manager login on the site
        if (!empty($this->item->id) && ($hint = RegformsHelper::managerViewHint((string) $this->item->status))) {
            Factory::getApplication()->enqueueMessage($hint, 'warning');
        }

        // Load form definitions for existing tournaments
        if (!empty($this->item->id)) {
            $model = $this->getModel();
            $this->formDefinitions = $model->getFormDefinitions($this->item->id);
            $this->formTree = $this->buildFormTree($this->formDefinitions);
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $this->roles = FormRoles::of($this->formDefinitions);
            $this->counts = SetupCheck::counts($db, (int) $this->item->id);
            [$this->setupCheckOn, $ignored] = SetupCheck::settings($db, (int) $this->item->id);
            if ($this->setupCheckOn && !$this->locked) {
                [$this->setupWarnings, $this->setupIgnored] = SetupCheck::split(SetupCheck::warnings($db, (int) $this->item->id), $ignored);
            }
        } else {
            $this->formDefinitions = [];
            $this->formTree = [];
        }

        $this->addToolbar();

        $this->getDocument()->addScriptOptions('com_regforms', [
            'baseUrl' => 'index.php?option=com_regforms',
        ]);

        $this->getDocument()->getWebAssetManager()->useStyle('com_regforms.admin')->useScript('bootstrap.dropdown');
        RegformsHelper::useDirtyForm($this->getDocument(), 'tournament', 'tournaments.saveImpact', ['tournament.export'],
            $this->locked ? RegformsHelper::LOCKED_SAVE_REASON : null);
        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);

        $isNew = empty($this->item->id);
        $title = $isNew ? Text::_('COM_REGFORMS_TOURNAMENT_NEW') : Text::_('COM_REGFORMS_TOURNAMENT_EDIT');

        ToolbarHelper::title($title, 'calendar');
        ToolbarHelper::apply('tournament.apply');
        ToolbarHelper::save('tournament.save');
        ToolbarHelper::cancel('tournament.cancel', $isNew ? 'JTOOLBAR_CANCEL' : 'JTOOLBAR_CLOSE');

        if (!$isNew) {
            ToolbarHelper::custom('tournament.duplicate', 'copy', '', 'COM_REGFORMS_DUPLICATE', false);
            ToolbarHelper::custom('tournament.export', 'download', '', 'COM_REGFORMS_EXPORT_JSON', false);
            ToolbarHelper::link('index.php?option=com_regforms&view=schedulesolver&id=' . (int) $this->item->id, 'COM_REGFORMS_SCHEDULESOLVER', 'calendar');
            ToolbarHelper::link('index.php?option=com_regforms&view=schedulereport&id=' . (int) $this->item->id, 'COM_REGFORMS_SCHEDULEREPORT', 'list');

            $testEntries = $this->getModel()->countTestEntries((int) $this->item->id);
            if ($testEntries > 0 && !$this->locked && Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_regforms')) {
                $this->getDocument()->getToolbar()
                    ->confirmButton('delete-test-entries', Text::plural('COM_REGFORMS_DELETE_TEST_ENTRIES', $testEntries), 'tournament.deleteTestEntries')
                    ->icon('icon-delete')
                    ->buttonClass('btn btn-danger')
                    ->message(Text::plural('COM_REGFORMS_DELETE_TEST_ENTRIES_CONFIRM', $testEntries))
                    ->listCheck(false);
            }
        }
    }

    /**
     * Build a hierarchical tree from the flat form definitions list.
     * Each node gets a 'children' array.
     */
    protected function buildFormTree(array $formDefs): array
    {
        $byId = [];
        foreach ($formDefs as $fd) {
            $fd->children = [];
            $byId[$fd->id] = $fd;
        }

        $tree = [];
        foreach ($byId as $fd) {
            if (!empty($fd->parent_form_id) && isset($byId[$fd->parent_form_id])) {
                $byId[$fd->parent_form_id]->children[] = $fd;
            } else {
                $tree[] = $fd;
            }
        }

        return $tree;
    }
}
