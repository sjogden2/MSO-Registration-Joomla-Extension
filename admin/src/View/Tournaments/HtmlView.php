<?php

namespace Joomla\Component\Regforms\Administrator\View\Tournaments;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

class HtmlView extends BaseHtmlView
{
    protected $items;
    protected $pagination;
    protected $state;

    public function display($tpl = null): void
    {
        $this->items = $this->get('Items');
        $this->pagination = $this->get('Pagination');
        $this->state = $this->get('State');

        $this->addToolbar();

        $this->getDocument()->getWebAssetManager()->useStyle('com_regforms.admin');
        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_REGFORMS_TOURNAMENTS'), 'calendar');
        ToolbarHelper::addNew('tournament.add');
        // Opens the Import Tournament Definition dialog (tmpl/tournaments/default.php), which says what it creates
        ToolbarHelper::custom('tournaments.importJson', 'upload', '', 'COM_REGFORMS_IMPORT_DEFINITION', false);
        ToolbarHelper::deleteList('COM_REGFORMS_TOURNAMENTS_DELETE_CONFIRM', 'tournaments.delete');

        if (Factory::getApplication()->getIdentity()->authorise('core.options', 'com_regforms')) {
            ToolbarHelper::preferences('com_regforms');
        }
    }
}
