<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Model\SchedulesolverModel;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\TournamentLock;

class SchedulesolverController extends BaseController
{
    protected $default_view = 'schedulesolver';

    public function getModel($name = 'Schedulesolver', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * POST (Apply in the solver's confirm dialog): write the reviewed proposal into the teams' self-schedule
     * entries. Needs core.edit; refused in a hidden tournament, and when the proposal changed since it was
     * shown (SchedulesolverModel::applyProposal). Back to the solver page with the outcome.
     */
    public function apply(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        $input = $app->getInput();
        $id = $input->getInt('id', 0);
        $formId = $input->getInt('form_id', 0);
        $keepOwn = $input->getBool('keep', false);
        $this->setRedirect($this->pageUrl($id, $formId, $keepOwn));

        if (!$app->getIdentity()->authorise('core.edit', 'com_regforms')) {
            $app->enqueueMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');
            return;
        }

        $refused = fn (string $why) => $app->enqueueMessage(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_NOT_APPLIED', $why), 'error');
        try {
            TournamentLock::assertEditable(Factory::getContainer()->get('DatabaseDriver'), $id);
        } catch (\RuntimeException $e) {
            $refused($e->getMessage());
            return;
        }
        try {
            $r = $this->getModel()->applyProposal($id, $formId, $input->post->getString('fingerprint', ''), $keepOwn);
        } catch (ValidationException $e) {
            $refused($e->getMessage());
            return;
        } catch (\Throwable $e) {
            $refused(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_APPLY_ERROR', ErrorLog::error('Schedule Solver apply failed', $e)));
            return;
        }

        // One sentence per part, each from the language file (plural forms by count)
        $teams = Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLIED_TEAMS', $r['teams']);
        if (($r['forms'] ?? 1) > 1) {
            $teams = Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_APPLIED_FORMS', $teams, $r['forms']);
        }
        $app->enqueueMessage(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_APPLIED', $teams,
            Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLIED_SLOTS', $r['slots']), $r['changed'], $r['cleared'], $r['notParticipating'], $r['notShown'],
            Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLIED_ENTRIES', $r['newEntries']))
            . ($r['pinsCleared'] ? ' ' . Text::plural('COM_REGFORMS_SCHEDULESOLVER_APPLIED_PINS', $r['pinsCleared']) : ''), 'success');
    }

    /** POST (the pin dialog): pin one cell to a timeslot. Back to the solver page, which solves again around it. */
    public function pin(): void
    {
        $in = Factory::getApplication()->getInput();
        $this->pinAction('COM_REGFORMS_SCHEDULESOLVER_NOT_PINNED', fn (SchedulesolverModel $m, int $id, int $formId) => $m->setPin($id, $formId,
            $in->getInt('entry', 0), $in->getInt('field', 0), trim($in->post->getString('start', ''))));
    }

    /** POST (the pin dialog, the Pinned times list): remove one pin. */
    public function unpin(): void
    {
        $in = Factory::getApplication()->getInput();
        $this->pinAction('COM_REGFORMS_SCHEDULESOLVER_NOT_UNPINNED', fn (SchedulesolverModel $m, int $id, int $formId) => $m->removePin($id, $formId,
            $in->getInt('entry', 0), $in->getInt('field', 0)));
    }

    /** POST (Clear pins): remove every pin of the form. */
    public function clearPins(): void
    {
        $this->pinAction('COM_REGFORMS_SCHEDULESOLVER_NOT_CLEARED', function (SchedulesolverModel $m, int $id, int $formId) {
            Factory::getApplication()->enqueueMessage(Text::plural('COM_REGFORMS_SCHEDULESOLVER_PINS_CLEARED', $m->clearPins($id, $formId)), 'success');
        });
    }

    /**
     * AJAX (GET, token): one cell's timeslots for the pin dialog (SchedulesolverModel::cellOptions). Read-only, but
     * only for those who may pin: core.edit, not in a hidden tournament.
     */
    public function options(): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        try {
            if (!Session::checkToken('get')) {
                throw new ValidationException(Text::_('JINVALID_TOKEN_NOTICE'));
            }
            $in = $app->getInput();
            $id = $in->getInt('id', 0);
            $this->assertMayEdit();
            if (($locked = TournamentLock::lockError(Factory::getContainer()->get('DatabaseDriver'), $id)) !== null) {
                throw new ValidationException($locked);
            }
            echo new JsonResponse($this->getModel()->cellOptions($id, $in->getInt('form_id', 0), $in->getInt('entry', 0), $in->getInt('field', 0), $in->getBool('keep', false)));
        } catch (ValidationException $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        } catch (\Throwable $e) {
            echo new JsonResponse(null, Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_TIMES_ERROR', ErrorLog::error('Schedule Solver pin options failed', $e)), true);
        }
        $app->close();
    }

    /**
     * Token, core.edit and a tournament that is not hidden, then $action; back to the solver page with the outcome
     * ($refused: the language key of "…was not done: %s"). The page solves again around the pins (the admin is
     * working on a proposal).
     */
    private function pinAction(string $refused, callable $action): void
    {
        $this->checkToken();
        $app = Factory::getApplication();
        $in = $app->getInput();
        $id = $in->getInt('id', 0);
        $formId = $in->getInt('form_id', 0);
        $this->setRedirect($this->pageUrl($id, $formId, $in->getBool('keep', false), true));
        try {
            $this->assertMayEdit();
            if (($locked = TournamentLock::lockError(Factory::getContainer()->get('DatabaseDriver'), $id)) !== null) {
                throw new ValidationException($locked);
            }
            $action($this->getModel(), $id, $formId);
        } catch (ValidationException $e) {
            $app->enqueueMessage(Text::sprintf($refused, $e->getMessage()), 'error');
        } catch (\Throwable $e) {
            $app->enqueueMessage(Text::sprintf($refused, Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_PIN_ERROR', ErrorLog::error('Schedule Solver pin failed', $e))), 'error');
        }
    }

    /** @throws ValidationException without core.edit */
    private function assertMayEdit(): void
    {
        if (!Factory::getApplication()->getIdentity()->authorise('core.edit', 'com_regforms')) {
            throw new ValidationException(Text::_('JERROR_ALERTNOAUTHOR'));
        }
    }

    /** The solver page; $solve: solved (Q4: opened without it, the page shows the stored picks) */
    private function pageUrl(int $id, int $formId, bool $keepOwn, bool $solve = false): string
    {
        return Route::_('index.php?option=com_regforms&view=schedulesolver&id=' . $id . ($formId ? '&form_id=' . $formId : '') . ($keepOwn ? '&keep=1' : '')
            . ($solve ? '&solve=1' : ''), false);
    }
}
