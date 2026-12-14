<?php

namespace Joomla\Component\Regforms\Administrator\View\Schedulesolver;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;

/**
 * Schedule Solver (tech_docs/ADMIN.md): without an id, the tournaments that have a schedule form; with one,
 * the proposal for one of its schedule forms (form_id, default the first single-select one) and Apply.
 */
class HtmlView extends BaseHtmlView
{
    public $tournamentId;
    public $formId;
    public $tournaments;
    public $report;
    /** Apply is offered: core.edit and the tournament is not hidden (the controller checks both again). */
    public bool $canApply = false;
    /** Hidden tournament: the proposal is shown, nothing can be applied. */
    public bool $locked = false;
    /** U11: each team's own stored picks are kept (as pins); a URL parameter, off by default. */
    public bool $keepOwn = false;

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $this->tournamentId = $app->getInput()->getInt('id', 0);
        $this->formId = $app->getInput()->getInt('form_id', 0);
        $this->keepOwn = $app->getInput()->getBool('keep', false);

        /** @var \Joomla\Component\Regforms\Administrator\Model\SchedulesolverModel $model */
        $model = $this->getModel();

        $wa = $this->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin');
        $wa->useStyle('com_regforms.schedulesolver');

        if ($this->tournamentId) {
            try {
                $this->report = $model->buildReport($this->tournamentId, $this->formId, true, $this->keepOwn);
            } catch (ValidationException $e) {
                $app->enqueueMessage($e->getMessage(), 'error');
                $app->redirect('index.php?option=com_regforms&view=schedulesolver');
                return;
            } catch (\Throwable $e) {
                $app->enqueueMessage('The proposal could not be built (reference ' . ErrorLog::error('Schedule Solver report failed', $e) . ').', 'error');
                $app->redirect('index.php?option=com_regforms&view=schedulesolver');
                return;
            }
            $this->locked = $this->report['tournament']->status === TournamentStatus::HIDDEN;
            $this->canApply = !$this->locked && $app->getIdentity()->authorise('core.edit', 'com_regforms');

            $wa->useScript('com_regforms.schedulesolver');
            $this->addToolbarReport();
            parent::display('solve');
            return;
        }

        $this->tournaments = $model->getTournamentSummaries();
        ToolbarHelper::title(Text::_('COM_REGFORMS_SCHEDULESOLVER'), 'calendar');
        parent::display($tpl);
    }

    protected function addToolbarReport(): void
    {
        $title = Text::_('COM_REGFORMS_SCHEDULESOLVER');
        if (!empty($this->report['tournament']->title)) {
            $title .= ': ' . $this->escape($this->report['tournament']->title);
        }
        ToolbarHelper::title($title, 'calendar');
        ToolbarHelper::back('JTOOLBAR_BACK', 'index.php?option=com_regforms&task=tournament.edit&id=' . (int) $this->tournamentId);
        $form = $this->report['selfScheduleFormDef'] ?? null;
        ToolbarHelper::link('index.php?option=com_regforms&view=schedulereport&id=' . (int) $this->tournamentId . ($form ? '&form_id=' . (int) $form->id : ''),
            'COM_REGFORMS_SCHEDULEREPORT', 'list');
    }
}
