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
    /** Q4 (Phase 10): the page solves only after Solve (solve=1); opened without it, it shows the stored picks. */
    public bool $solve = false;

    /** The strings media/js/schedulesolver.js builds (the pin dialog) */
    private const SCRIPT_KEYS = [
        'COM_REGFORMS_SCHEDULESOLVER_PLACES_NO_LIMIT', 'COM_REGFORMS_SCHEDULESOLVER_PLACES_NONE', 'COM_REGFORMS_SCHEDULESOLVER_PLACES_TAKEN',
        'COM_REGFORMS_SCHEDULESOLVER_PLACES_TAKEN_1', 'COM_REGFORMS_SCHEDULESOLVER_PLACES_PINNED', 'COM_REGFORMS_SCHEDULESOLVER_PLACES_OTHERS',
        'COM_REGFORMS_SCHEDULESOLVER_PLACES_MOVES', 'COM_REGFORMS_SCHEDULESOLVER_PIN_DIALOG_TEAM', 'COM_REGFORMS_SCHEDULESOLVER_PINNED',
        'COM_REGFORMS_SCHEDULESOLVER_OWN_PICK', 'COM_REGFORMS_SCHEDULESOLVER_PROPOSED_NOW', 'COM_REGFORMS_SCHEDULESOLVER_PIN_BREAKS',
        'COM_REGFORMS_SCHEDULESOLVER_PIN_ACCEPTED', 'COM_REGFORMS_SCHEDULESOLVER_NO_TIMESLOTS', 'COM_REGFORMS_SCHEDULESOLVER_READING_TIMES',
        'COM_REGFORMS_SCHEDULESOLVER_TIMES_FAILED', 'COM_REGFORMS_SCHEDULESOLVER_SOLVING',
    ];

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $this->tournamentId = $app->getInput()->getInt('id', 0);
        $this->formId = $app->getInput()->getInt('form_id', 0);
        $this->keepOwn = $app->getInput()->getBool('keep', false);
        $this->solve = $app->getInput()->getBool('solve', false);

        /** @var \Joomla\Component\Regforms\Administrator\Model\SchedulesolverModel $model */
        $model = $this->getModel();

        $wa = $this->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin');
        $wa->useStyle('com_regforms.schedulesolver');

        if ($this->tournamentId) {
            try {
                $this->report = $model->buildReport($this->tournamentId, $this->formId, $this->solve, $this->keepOwn, !$this->solve);
            } catch (ValidationException $e) {
                $app->enqueueMessage($e->getMessage(), 'error');
                $app->redirect('index.php?option=com_regforms&view=schedulesolver');
                return;
            } catch (\Throwable $e) {
                $app->enqueueMessage(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_BUILD_FAILED', ErrorLog::error('Schedule Solver report failed', $e)), 'error');
                $app->redirect('index.php?option=com_regforms&view=schedulesolver');
                return;
            }
            $this->locked = $this->report['tournament']->status === TournamentStatus::HIDDEN;
            $this->canApply = !$this->locked && $app->getIdentity()->authorise('core.edit', 'com_regforms');

            $wa->useScript('com_regforms.schedulesolver');
            foreach (self::SCRIPT_KEYS as $key) {
                Text::script($key);
            }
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
