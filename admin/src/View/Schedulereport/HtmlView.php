<?php

namespace Joomla\Component\Regforms\Administrator\View\Schedulereport;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ErrorLog;

/**
 * Schedule report (tech_docs/ADMIN.md "Schedule report"): one schedule form of a tournament (form_id, default the
 * first), every team against every event as stored, with the flags; CSV per team or per student. Read-only, so it
 * stays available in a hidden tournament.
 */
class HtmlView extends BaseHtmlView
{
    public int $tournamentId = 0;
    /** SchedulereportModel::build() */
    public array $data = [];

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $this->tournamentId = $app->getInput()->getInt('id', 0);
        if (!$this->tournamentId) {
            $app->enqueueMessage(Text::_('COM_REGFORMS_SCHEDULEREPORT_CHOOSE'), 'info');
            $app->redirect('index.php?option=com_regforms&view=schedulesolver');   // the tournaments with a schedule form
            return;
        }

        /** @var \Joomla\Component\Regforms\Administrator\Model\SchedulereportModel $model */
        $model = $this->getModel();
        try {
            $this->data = $model->build($this->tournamentId, $app->getInput()->getInt('form_id', 0));
        } catch (ValidationException $e) {
            $app->enqueueMessage($e->getMessage(), 'error');
            $app->redirect('index.php?option=com_regforms&view=tournaments');
            return;
        } catch (\Throwable $e) {
            $app->enqueueMessage(Text::sprintf('COM_REGFORMS_SCHEDULEREPORT_BUILD_FAILED', ErrorLog::error('Schedule report failed', $e)), 'error');
            $app->redirect('index.php?option=com_regforms&task=tournament.edit&id=' . $this->tournamentId);
            return;
        }

        $wa = $this->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin');
        $wa->useStyle('com_regforms.schedulesolver');
        $wa->useScript('com_regforms.schedulereport');

        $this->addToolbar();
        parent::display($tpl);
    }

    protected function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_REGFORMS_SCHEDULEREPORT') . ': ' . $this->escape($this->data['tournament']->title), 'list');
        ToolbarHelper::back('JTOOLBAR_BACK', 'index.php?option=com_regforms&task=tournament.edit&id=' . $this->tournamentId);
        if ($this->data['form'] && $this->data['report']) {
            $export = 'index.php?option=com_regforms&task=schedulereport.export&id=' . $this->tournamentId . '&form_id=' . (int) $this->data['form']->id
                . '&' . Session::getFormToken() . '=1&type=';
            ToolbarHelper::link($export . 'teams', 'COM_REGFORMS_SCHEDULEREPORT_EXPORT_TEAMS', 'download');
            ToolbarHelper::link($export . 'students', 'COM_REGFORMS_SCHEDULEREPORT_EXPORT_STUDENTS', 'download');
        }
        ToolbarHelper::link('index.php?option=com_regforms&view=schedulesolver&id=' . $this->tournamentId
            . ($this->data['form'] ? '&form_id=' . (int) $this->data['form']->id : ''), 'COM_REGFORMS_SCHEDULESOLVER', 'calendar');
    }
}
