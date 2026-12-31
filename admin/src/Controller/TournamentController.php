<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;
use Joomla\CMS\Router\Route;

class TournamentController extends FormController
{
    protected $text_prefix = 'COM_REGFORMS_TOURNAMENT';

    public function getModel($name = 'Tournament', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Duplicate a tournament (forms, fields, email templates; no submissions) as a new draft.
     */
    public function duplicate(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0);
        if (!$id) {
            $jform = $app->getInput()->get('jform', [], 'array');
            $id = (int) ($jform['id'] ?? 0);
        }

        if (!$app->getIdentity()->authorise('core.create', 'com_regforms')) {
            $app->enqueueMessage(\Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_regforms&view=tournaments', false));
            return;
        }

        $model = $this->getModel();
        $newId = $id ? $model->duplicate($id) : false;

        if (!$newId) {
            $app->enqueueMessage($id ? $model->getError() : Text::_('COM_REGFORMS_GONE_TOURNAMENT'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_regforms&view=tournaments', false));
            return;
        }

        $app->enqueueMessage(Text::_('COM_REGFORMS_TOURNAMENT_DUPLICATED'), 'message');
        $this->holdEditId($this->context, $newId);
        $this->setRedirect(Route::_('index.php?option=com_regforms&task=tournament.edit&id=' . $newId, false));
    }

    /**
     * Delete every test entry of the tournament (entries made in draft, with everything under them).
     */
    public function deleteTestEntries(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0) ?: (int) ($app->getInput()->get('jform', [], 'array')['id'] ?? 0);
        $back = Route::_('index.php?option=com_regforms&view=tournament&layout=edit&id=' . $id, false);

        if (!$app->getIdentity()->authorise('core.delete', 'com_regforms')) {
            $app->enqueueMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');
            $this->setRedirect($back);
            return;
        }

        try {
            TournamentLock::assertEditable(Factory::getContainer()->get('DatabaseDriver'), $id);
        } catch (\RuntimeException $e) {
            $app->enqueueMessage($e->getMessage(), 'error');
            $this->setRedirect($back);
            return;
        }

        $deleted = $this->getModel()->deleteTestEntries($id);
        $app->enqueueMessage(Text::plural('COM_REGFORMS_N_TEST_ENTRIES_DELETED', $deleted), 'message');
        $this->setRedirect($back);
    }

    /**
     * Warn when a tournament that is no longer a draft still holds test entries: their links
     * (sent in test emails) now reach a live tournament.
     */
    protected function postSaveHook(BaseDatabaseModel $model, $validData = []): void
    {
        $id = (int) $model->getState($model->getName() . '.id');
        if (!$id || ($validData['status'] ?? '') === TournamentStatus::DRAFT) {
            return;
        }

        $count = $this->getModel()->countTestEntries($id);
        if ($count > 0) {
            Factory::getApplication()->enqueueMessage(Text::plural('COM_REGFORMS_TEST_ENTRIES_REMAIN', $count), 'warning');
        }
    }

    /**
     * Export a tournament definition as a JSON file download.
     */
    public function export(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0);
        if (!$id) {
            $jform = $app->getInput()->get('jform', [], 'array');
            $id = (int) ($jform['id'] ?? 0);
        }

        if (!$id) {
            $app->enqueueMessage(Text::_('COM_REGFORMS_GONE_TOURNAMENT'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_regforms&view=tournaments', false));
            return;
        }

        $model = $this->getModel();
        $data = $model->exportToJson($id);

        if ($data === false) {
            $app->enqueueMessage($model->getError(), 'error');
            $this->setRedirect(Route::_('index.php?option=com_regforms&task=tournament.edit&id=' . $id, false));
            return;
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $filename = $data['tournament']['slug'] . '.json';

        $app->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
        $app->setHeader('Content-Type', 'application/json; charset=utf-8');
        $app->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $app->setHeader('Content-Length', strlen($json));
        $app->sendHeaders();

        echo $json;
        $app->close();
    }
}
