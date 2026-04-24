<?php

namespace Joomla\Component\Regforms\Administrator\View\Schedulesolver;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Session\Session;

class HtmlView extends BaseHtmlView
{
    public $tournamentId;
    public $tournaments;
    public $report;

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $this->tournamentId = $app->getInput()->getInt('id', 0);

        /** @var \Joomla\Component\Regforms\Administrator\Model\SchedulesolverModel $model */
        $model = $this->getModel();

        $wa = $app->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.schedulesolver');

        if ($this->tournamentId) {
            try {
                $this->report = $model->buildReport($this->tournamentId);
            } catch (\Exception $e) {
                $app->enqueueMessage($e->getMessage(), 'error');
                $app->redirect('index.php?option=com_regforms&view=schedulesolver');
                return;
            }

            $wa->useScript('com_regforms.schedulesolver');

            $app->getDocument()->addScriptOptions('com_regforms.schedulesolver', [
                'token' => Session::getFormToken(),
                'tournamentId' => (int) $this->tournamentId,
                'applyUrl' => 'index.php?option=com_regforms&task=schedulesolver.apply&format=json',
            ]);

            $this->addToolbarReport();
            parent::display('solve');
            return;
        }

        $this->tournaments = $model->getTournamentSummaries();
        $this->addToolbarLanding();
        parent::display($tpl);
    }

    protected function addToolbarLanding(): void
    {
        ToolbarHelper::title(Text::_('COM_REGFORMS_SCHEDULESOLVER'), 'calendar');
    }

    protected function addToolbarReport(): void
    {
        $title = Text::_('COM_REGFORMS_SCHEDULESOLVER');
        if (!empty($this->report['tournament']->title)) {
            $title .= ': ' . $this->escape($this->report['tournament']->title);
        }
        ToolbarHelper::title($title, 'calendar');
        ToolbarHelper::back('JTOOLBAR_BACK', 'index.php?option=com_regforms&view=tournament&layout=edit&id=' . (int) $this->tournamentId);
    }
}
