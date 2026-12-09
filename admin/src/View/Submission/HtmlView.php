<?php

namespace Joomla\Component\Regforms\Administrator\View\Submission;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;

class HtmlView extends BaseHtmlView
{
    protected $item;

    public function display($tpl = null): void
    {
        $model = $this->getModel();
        $id = Factory::getApplication()->getInput()->getInt('id', 0);
        $this->item = $model->getSubmissionWithValues($id);

        $this->addToolbar();

        $this->getDocument()->getWebAssetManager()->useStyle('com_regforms.admin');
        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);

        ToolbarHelper::title(Text::_('COM_REGFORMS_SUBMISSION_DETAIL'), 'list');
        ToolbarHelper::back('JTOOLBAR_BACK', 'index.php?option=com_regforms&view=submissions');
    }
}
