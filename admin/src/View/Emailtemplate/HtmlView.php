<?php

namespace Joomla\Component\Regforms\Administrator\View\Emailtemplate;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;

class HtmlView extends BaseHtmlView
{
    public $item;
    public $form;
    public $formDefinitionId;
    public $placeholders;
    public $emailFields;

    public function display($tpl = null): void
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');

        $this->formDefinitionId = $this->item->form_definition_id
            ?? Factory::getApplication()->getInput()->getInt('form_definition_id', 0);

        // Load available placeholders and email fields
        if ($this->formDefinitionId) {
            $model = $this->getModel();
            $this->placeholders = $model->getAvailablePlaceholders($this->formDefinitionId);
            $this->emailFields = $model->getEmailFields($this->formDefinitionId);
        } else {
            $this->placeholders = ['own' => [], 'ownTitle' => '', 'ownCode' => '', 'parents' => [], 'children' => []];
            $this->emailFields = [];
        }

        $this->addToolbar();

        $this->getDocument()->getWebAssetManager()->useStyle('com_regforms.admin');
        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);

        $isNew = empty($this->item->id);
        $title = $isNew ? Text::_('COM_REGFORMS_EMAILTEMPLATE_NEW') : Text::_('COM_REGFORMS_EMAILTEMPLATE_EDIT');

        ToolbarHelper::title($title, 'envelope');
        ToolbarHelper::apply('emailtemplate.apply');
        ToolbarHelper::save('emailtemplate.save');
        ToolbarHelper::cancel('emailtemplate.cancel');
    }
}
