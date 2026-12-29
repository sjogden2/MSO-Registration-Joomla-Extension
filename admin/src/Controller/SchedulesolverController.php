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

        try {
            TournamentLock::assertEditable(Factory::getContainer()->get('DatabaseDriver'), $id);
        } catch (\RuntimeException $e) {
            $app->enqueueMessage('The proposal was not applied: ' . $e->getMessage(), 'error');
            return;
        }
        try {
            $r = $this->getModel()->applyProposal($id, $formId, $input->post->getString('fingerprint', ''), $keepOwn);
        } catch (ValidationException $e) {
            $app->enqueueMessage('The proposal was not applied: ' . $e->getMessage(), 'error');
            return;
        } catch (\Throwable $e) {
            $app->enqueueMessage('The proposal was not applied: an error occurred (reference ' . ErrorLog::error('Schedule Solver apply failed', $e) . '). Nothing was written.', 'error');
            return;
        }

        $app->enqueueMessage(sprintf(
            'Proposal applied to %d %s%s: %d %s written (%d replacing a different pick), %d cleared, %d set to "Will not participate", %d removed by show rules, %d new self-schedule %s. No emails were sent.%s',
            $r['teams'], $r['teams'] === 1 ? 'team' : 'teams', ($r['forms'] ?? 1) > 1 ? ' of ' . $r['forms'] . ' forms solved together' : '',
            $r['slots'], $r['slots'] === 1 ? 'timeslot' : 'timeslots', $r['changed'], $r['cleared'], $r['notParticipating'], $r['notShown'],
            $r['newEntries'], $r['newEntries'] === 1 ? 'entry' : 'entries',
            $r['pinsCleared'] ? ' ' . $r['pinsCleared'] . ($r['pinsCleared'] === 1 ? ' pin was' : ' pins were') . ' cleared.' : ''
        ), 'success');
    }

    /** POST (the pin dialog): pin one cell to a timeslot. Back to the solver page, which solves again around it. */
    public function pin(): void
    {
        $in = Factory::getApplication()->getInput();
        $this->pinAction('The time was not pinned', fn (SchedulesolverModel $m, int $id, int $formId) => $m->setPin($id, $formId,
            $in->getInt('entry', 0), $in->getInt('field', 0), trim($in->post->getString('start', ''))));
    }

    /** POST (the pin dialog, the Pinned times list): remove one pin. */
    public function unpin(): void
    {
        $in = Factory::getApplication()->getInput();
        $this->pinAction('The pin was not removed', fn (SchedulesolverModel $m, int $id, int $formId) => $m->removePin($id, $formId,
            $in->getInt('entry', 0), $in->getInt('field', 0)));
    }

    /** POST (Clear pins): remove every pin of the form. */
    public function clearPins(): void
    {
        $this->pinAction('The pins were not cleared', function (SchedulesolverModel $m, int $id, int $formId) {
            $n = $m->clearPins($id, $formId);
            Factory::getApplication()->enqueueMessage($n . ($n === 1 ? ' pin' : ' pins') . ' cleared.', 'success');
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
            echo new JsonResponse(null, 'The times could not be read (reference ' . ErrorLog::error('Schedule Solver pin options failed', $e) . ').', true);
        }
        $app->close();
    }

    /** Token, core.edit and a tournament that is not hidden, then $action; back to the solver page with the outcome. */
    private function pinAction(string $refused, callable $action): void
    {
        $this->checkToken();
        $app = Factory::getApplication();
        $in = $app->getInput();
        $id = $in->getInt('id', 0);
        $formId = $in->getInt('form_id', 0);
        $this->setRedirect($this->pageUrl($id, $formId, $in->getBool('keep', false)));
        try {
            $this->assertMayEdit();
            if (($locked = TournamentLock::lockError(Factory::getContainer()->get('DatabaseDriver'), $id)) !== null) {
                throw new ValidationException($locked);
            }
            $action($this->getModel(), $id, $formId);
        } catch (ValidationException $e) {
            $app->enqueueMessage($refused . ': ' . $e->getMessage(), 'error');
        } catch (\Throwable $e) {
            $app->enqueueMessage($refused . ': an error occurred (reference ' . ErrorLog::error('Schedule Solver pin failed', $e) . ').', 'error');
        }
    }

    /** @throws ValidationException without core.edit */
    private function assertMayEdit(): void
    {
        if (!Factory::getApplication()->getIdentity()->authorise('core.edit', 'com_regforms')) {
            throw new ValidationException(Text::_('JERROR_ALERTNOAUTHOR'));
        }
    }

    private function pageUrl(int $id, int $formId, bool $keepOwn): string
    {
        return Route::_('index.php?option=com_regforms&view=schedulesolver&id=' . $id . ($formId ? '&form_id=' . $formId : '') . ($keepOwn ? '&keep=1' : ''), false);
    }
}
