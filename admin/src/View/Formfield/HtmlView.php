<?php

namespace Joomla\Component\Regforms\Administrator\View\Formfield;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Model\FormfieldModel;

class HtmlView extends BaseHtmlView
{
    protected $item;
    protected $form;
    protected $fieldTypes;
    protected $formDefinitionId;

    public function display($tpl = null): void
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');
        $this->fieldTypes = FormfieldModel::getFieldTypes();

        $this->formDefinitionId = $this->item->form_definition_id
            ?? Factory::getApplication()->getInput()->getInt('form_definition_id', 0);

        $this->addToolbar();

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin');
        $wa->useScript('com_regforms.formfield-editor');
        RegformsHelper::useDirtyForm($this->getDocument(), 'formfield', 'formfields.saveImpact');

        // Option capacity limits, keyed by option text (media/js/formfield-editor.js)
        $config = $this->item->field_config ?? null;
        $config = is_string($config) ? json_decode($config, true) : (array) $config;
        $this->getDocument()->addScriptOptions('com_regforms.formfield', [
            'optionLimits' => (object) ($config['optionLimits'] ?? []),
        ]);

        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);

        $isNew = empty($this->item->id);
        $title = $isNew ? Text::_('COM_REGFORMS_FORMFIELD_NEW') : Text::_('COM_REGFORMS_FORMFIELD_EDIT');

        ToolbarHelper::title($title, 'list');
        ToolbarHelper::apply('formfield.apply');
        ToolbarHelper::save('formfield.save');
        ToolbarHelper::cancel('formfield.cancel');
    }
}
