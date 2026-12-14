<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Model\RemindersModel;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseInterface;

/**
 * Reminders (plan Phase 7, U8; tech_docs/ADMIN.md "Reminders"): preview one email, send a batch. Edit permission;
 * not in a hidden tournament.
 */
class RemindersController extends BaseController
{
    /** AJAX (GET): the email one invitation makes for one entry */
    public function preview(): void
    {
        Session::checkToken('get') or die('Invalid Token');
        $in = Factory::getApplication()->getInput();
        $this->json(fn (RemindersModel $m) => $m->preview($in->getInt('tournament_id', 0), $in->getInt('linked_form_id', 0),
            $in->getInt('template_id', 0), $in->getInt('entry_id', 0), $in->getBool('prefix', false), $in->getCmd('who', RemindersModel::MISSING)));
    }

    /** AJAX (POST): send the ticked invitations to a batch of entries */
    public function send(): void
    {
        Session::checkToken('post') or die('Invalid Token');
        $in = Factory::getApplication()->getInput();
        $tournamentId = $in->getInt('tournament_id', 0);
        $this->json(function (RemindersModel $m) use ($in, $tournamentId) {
            $locked = TournamentLock::lockError(Factory::getContainer()->get(DatabaseInterface::class), $tournamentId);
            if ($locked !== null) {
                throw new ValidationException($locked);
            }

            return $m->send($tournamentId, $in->getInt('linked_form_id', 0), (array) $in->get('template_ids', [], 'array'),
                (array) $in->get('entry_ids', [], 'array'), $in->getBool('prefix', false), $in->getCmd('who', RemindersModel::MISSING));
        });
    }

    private function json(callable $action): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        try {
            if (!$app->getIdentity()->authorise('core.edit', 'com_regforms')) {
                throw new ValidationException(Text::_('JERROR_ALERTNOAUTHOR'));
            }
            /** @var RemindersModel $model */
            $model = $this->getModel('Reminders', 'Administrator', ['ignore_request' => true]);
            echo new JsonResponse($action($model));
        } catch (ValidationException $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        } catch (\Throwable $e) {
            echo new JsonResponse(null, 'Reminders failed (reference ' . ErrorLog::error('Reminders failed', $e) . ').', true);
        }
        $app->close();
    }
}
