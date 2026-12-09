<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Service\SaveImpact;

class TournamentsController extends AdminController
{
    protected $text_prefix = 'COM_REGFORMS_TOURNAMENTS';

    /**
     * AJAX (POST): what saving the posted editor form would do (SaveImpact; shown before the save).
     */
    public function saveImpact(): void
    {
        SaveImpact::respond('tournament');
    }

    public function getModel($name = 'Tournament', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Import a tournament definition from an uploaded JSON file.
     */
    public function import(): void
    {
        Session::checkToken() or die('Invalid Token');

        $app = Factory::getApplication();
        $redirect = Route::_('index.php?option=com_regforms&view=tournaments', false);

        if (!$app->getIdentity()->authorise('core.create', 'com_regforms')) {
            $app->enqueueMessage(\Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR'), 'error');
            $this->setRedirect($redirect);
            return;
        }

        $file = $app->getInput()->files->get('import_file');

        if (empty($file) || empty($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
            $app->enqueueMessage('No file uploaded or upload error.', 'error');
            $this->setRedirect($redirect);
            return;
        }

        $contents = file_get_contents($file['tmp_name']);
        $data = json_decode($contents, true);

        if ($data === null) {
            $app->enqueueMessage('Invalid JSON file: ' . json_last_error_msg(), 'error');
            $this->setRedirect($redirect);
            return;
        }

        $model = $this->getModel();
        $newId = $model->importFromJson($data);

        if ($newId === false) {
            $app->enqueueMessage($model->getError(), 'error');
            $this->setRedirect($redirect);
            return;
        }

        foreach ($model->importWarnings as $warning) {
            $app->enqueueMessage($warning, 'warning');
        }
        $app->enqueueMessage('Tournament imported successfully.', 'message');
        $this->setRedirect(Route::_('index.php?option=com_regforms&task=tournament.edit&id=' . $newId, false));
    }
}
