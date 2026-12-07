<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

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
            $app->enqueueMessage($id ? $model->getError() : 'No tournament selected.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_regforms&view=tournaments', false));
            return;
        }

        $app->enqueueMessage('Tournament duplicated as a draft.', 'message');
        $this->holdEditId($this->context, $newId);
        $this->setRedirect(Route::_('index.php?option=com_regforms&task=tournament.edit&id=' . $newId, false));
    }

    /**
     * Export a tournament definition as a JSON file download.
     */
    public function export(): void
    {
        Session::checkToken() or die('Invalid Token');

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0);
        if (!$id) {
            $jform = $app->getInput()->get('jform', [], 'array');
            $id = (int) ($jform['id'] ?? 0);
        }

        if (!$id) {
            $app->enqueueMessage('No tournament selected.', 'error');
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
