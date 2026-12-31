<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Service\SaveImpact;
use Joomla\Component\Regforms\Administrator\Service\SetupCheck;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseInterface;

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

    /**
     * AJAX (POST): ignore or stop ignoring one setup check warning of a tournament (N51). Saved at once, like the
     * editor's deletes; the key is a warning key (SetupCheck::validKey), stored in setup_ignored.
     */
    public function setupIgnore(): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        try {
            if (!Session::checkToken('post')) {
                throw new \RuntimeException(Text::_('JINVALID_TOKEN'));
            }
            if (!$app->getIdentity()->authorise('core.edit', 'com_regforms')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }
            $input = $app->getInput();
            $id = $input->getInt('tournament_id', 0);
            $key = trim($input->getString('key', ''));
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            TournamentLock::assertEditable($db, $id);
            if (!SetupCheck::validKey($key)) {
                throw new \RuntimeException('Not a setup check warning: "' . $key . '".');
            }
            [, $ignored] = SetupCheck::settings($db, $id);
            $ignored = $input->getInt('ignore', 1) ? array_values(array_unique([...$ignored, $key])) : array_values(array_diff($ignored, [$key]));
            $db->setQuery($db->getQuery(true)->update($db->quoteName('#__regforms_tournaments'))
                ->set($db->quoteName('setup_ignored') . ' = ' . $db->quote(json_encode($ignored)))
                ->where($db->quoteName('id') . ' = ' . $id))->execute();
            echo new JsonResponse(['ignored' => $ignored]);
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }
        $app->close();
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
            $app->enqueueMessage(Text::_('COM_REGFORMS_IMPORT_DEFINITION_NO_FILE'), 'error');
            $this->setRedirect($redirect);
            return;
        }

        $contents = file_get_contents($file['tmp_name']);
        $data = json_decode($contents, true);

        if ($data === null) {
            $app->enqueueMessage(Text::sprintf('COM_REGFORMS_IMPORT_DEFINITION_NOT_JSON', json_last_error_msg()), 'error');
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
        $app->enqueueMessage(Text::_('COM_REGFORMS_IMPORT_DEFINITION_DONE'), 'message');
        $this->setRedirect(Route::_('index.php?option=com_regforms&task=tournament.edit&id=' . $newId, false));
    }
}
