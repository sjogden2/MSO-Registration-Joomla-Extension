<?php

namespace Joomla\Component\Regforms\Administrator\View\Tournament;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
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

    /** Public page address of a saved tournament (P7), and the draft/closed notice for managers (P2). */
    public string $publicUrl = '';
    public string $managerAlert = '';

    public function display($tpl = null): void
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');
        $this->locked = !empty($this->item->id) && RegformsHelper::lockEditor($this->form, (int) $this->item->id, ['status']);
        if (!empty($this->item->id)) {
            // N27 / P2: a draft's public page needs a manager login on the site (one line, dismissible)
            $this->managerAlert = RegformsHelper::managerViewAlert((string) $this->item->status);
            if ((string) $this->item->slug !== '') {
                $this->publicUrl = rtrim(Uri::root(), '/') . '/registration/' . $this->item->slug;
            }
        }
        $this->senderPlaceholders();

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

        $this->getDocument()->getWebAssetManager()->useStyle('com_regforms.admin')->useScript('bootstrap.dropdown')->useScript('com_regforms.admin-editor');
        foreach (['COM_REGFORMS_SETUP_THINGS', 'COM_REGFORMS_SETUP_THINGS_1', 'COM_REGFORMS_SETUP_IGNORED', 'COM_REGFORMS_SETUP_IGNORED_1',
            'COM_REGFORMS_SETUP_IGNORE', 'COM_REGFORMS_SETUP_STOP_IGNORING', 'COM_REGFORMS_SETUP_NOT_CHANGED', 'COM_REGFORMS_PUBLIC_URL_COPIED',
            'COM_REGFORMS_DELETE_FORM_LOADING', 'COM_REGFORMS_DELETE_FORM_INTRO', 'COM_REGFORMS_DELETE_FORM_INTRO_BENEATH',
            'COM_REGFORMS_DELETE_FORM_FORMS', 'COM_REGFORMS_DELETE_FORM_FORMS_1', 'COM_REGFORMS_DELETE_FORM_QUESTIONS', 'COM_REGFORMS_DELETE_FORM_QUESTIONS_1',
            'COM_REGFORMS_DELETE_FORM_TEMPLATES', 'COM_REGFORMS_DELETE_FORM_TEMPLATES_1', 'COM_REGFORMS_DELETE_FORM_ENTRIES', 'COM_REGFORMS_DELETE_FORM_ENTRIES_1',
            'COM_REGFORMS_DELETE_FORM_WITH_ANSWERS', 'COM_REGFORMS_DELETE_FORM_WITH_ANSWERS_TEST', 'COM_REGFORMS_DELETE_FORM_TEST_ENTRIES',
            'COM_REGFORMS_DELETE_FORM_TEST_ENTRIES_1', 'COM_REGFORMS_DELETE_FORM_REFUSED', 'COM_REGFORMS_DELETE_FORM_REFERENCES',
            'COM_REGFORMS_DELETE_FORM_NO_REFERENCES', 'COM_REGFORMS_DELETE_FORM_UNDO'] as $key) {
            Text::script($key);
        }
        RegformsHelper::useDirtyForm($this->getDocument(), 'tournament', 'tournaments.saveImpact', ['tournament.export'],
            $this->locked ? Text::_(RegformsHelper::LOCKED_SAVE_REASON_KEY) : null);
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
        ToolbarHelper::cancel('tournament.cancel', 'JTOOLBAR_CLOSE');   // P5: Close everywhere

        if (!$isNew) {
            // P5: groups Tournament (Duplicate, Export Definition) and Schedule (Solver, Report), each after a divider
            $bar = $this->getDocument()->getToolbar();
            $bar->standardButton('copy', 'COM_REGFORMS_DUPLICATE', 'tournament.duplicate')->listCheck(false)->attributes(['data-rf-group-start' => 'tournament']);
            ToolbarHelper::custom('tournament.export', 'download', '', 'COM_REGFORMS_EXPORT_DEFINITION', false);
            $bar->linkButton('calendar', 'COM_REGFORMS_SCHEDULESOLVER')->url('index.php?option=com_regforms&view=schedulesolver&id=' . (int) $this->item->id)
                ->attributes(['data-rf-group-start' => 'schedule']);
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
     * P6: the sender fields show, as their placeholder, what is used when they are empty (the site's mail settings).
     */
    private function senderPlaceholders(): void
    {
        $app = Factory::getApplication();
        $site = fn (string $value) => $value !== '' ? Text::sprintf('COM_REGFORMS_SITE_VALUE', $value) : '';
        $this->form->setFieldAttribute('email_from_name', 'hint', $site(trim((string) $app->get('fromname', ''))));
        $this->form->setFieldAttribute('email_from', 'hint', $site(trim((string) $app->get('mailfrom', ''))));
        $replyTo = trim((string) $app->get('replyto', ''));
        $this->form->setFieldAttribute('email_reply_to', 'hint', $replyTo !== '' ? $site($replyTo) : Text::_('COM_REGFORMS_REPLY_TO_NONE'));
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
