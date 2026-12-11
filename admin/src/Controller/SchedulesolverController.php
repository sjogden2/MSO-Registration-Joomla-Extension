<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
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
        $this->setRedirect(Route::_('index.php?option=com_regforms&view=schedulesolver&id=' . $id . ($formId ? '&form_id=' . $formId : ''), false));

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
            $r = $this->getModel()->applyProposal($id, $formId, $input->post->getString('fingerprint', ''));
        } catch (ValidationException $e) {
            $app->enqueueMessage('The proposal was not applied: ' . $e->getMessage(), 'error');
            return;
        } catch (\Throwable $e) {
            $app->enqueueMessage('The proposal was not applied: an error occurred (reference ' . ErrorLog::error('Schedule Solver apply failed', $e) . '). Nothing was written.', 'error');
            return;
        }

        $app->enqueueMessage(sprintf(
            'Proposal applied to %d %s: %d %s written (%d replacing a different pick), %d cleared, %d set to "Will not participate", %d removed by show rules, %d new self-schedule %s. No emails were sent.',
            $r['teams'], $r['teams'] === 1 ? 'team' : 'teams',
            $r['slots'], $r['slots'] === 1 ? 'timeslot' : 'timeslots', $r['changed'], $r['cleared'], $r['notParticipating'], $r['notShown'],
            $r['newEntries'], $r['newEntries'] === 1 ? 'entry' : 'entries'
        ), 'success');
    }
}
