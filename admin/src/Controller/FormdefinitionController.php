<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;

class FormdefinitionController extends FormController
{
    protected $text_prefix = 'COM_REGFORMS_FORMDEFINITION';

    public function getModel($name = 'Formdefinition', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    protected function getRedirectToItemAppend($recordId = null, $urlVar = 'id')
    {
        $append = parent::getRedirectToItemAppend($recordId, $urlVar);
        $input = Factory::getApplication()->getInput();
        $tournamentId = $input->getInt('tournament_id', 0);
        $parentFormId = $input->getInt('parent_form_id', 0);
        $relationshipType = $input->getString('relationship_type', '');

        if ($tournamentId) {
            $append .= '&tournament_id=' . $tournamentId;
        }
        if ($parentFormId) {
            $append .= '&parent_form_id=' . $parentFormId;
        }
        if ($relationshipType) {
            $append .= '&relationship_type=' . urlencode($relationshipType);
        }

        return $append;
    }

    /**
     * After save, redirect back to the tournament editor.
     */
    protected function postSaveHook($model, $validData = [])
    {
        // Only redirect to parent on "Save & Close", not on "Save" (apply)
        if ($this->getTask() === 'apply') {
            return;
        }

        $tournamentId = $validData['tournament_id'] ?? Factory::getApplication()->getInput()->getInt('tournament_id', 0);

        if ($tournamentId) {
            $this->setRedirect(
                Route::_('index.php?option=com_regforms&task=tournament.edit&id=' . $tournamentId, false)
            );
        }
    }

    public function cancel($key = null)
    {
        $tournamentId = Factory::getApplication()->getInput()->getInt('tournament_id', 0);

        if ($tournamentId) {
            $this->setRedirect(
                Route::_('index.php?option=com_regforms&task=tournament.edit&id=' . $tournamentId, false)
            );
            return true;
        }

        // Fallback to tournaments list
        $this->setRedirect(Route::_('index.php?option=com_regforms&view=tournaments', false));
        return true;
    }
}
