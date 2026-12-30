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
        // N51: the Add menu's preset (FormRoles::PRESETS) reaches the new form's page
        if (($preset = $input->getCmd('preset', '')) !== '') {
            $append .= '&preset=' . $preset;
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

    /**
     * Close returns to the form's tournament. Edit URLs don't carry tournament_id, so fall back to
     * the posted record value; with neither (new record opened without context) go to the list.
     */
    public function cancel($key = null)
    {
        // Token check, edit-id release and session cleanup
        if (!parent::cancel($key)) {
            return false;
        }

        $input = Factory::getApplication()->getInput();
        $tournamentId = $input->getInt('tournament_id', 0)
            ?: (int) ($input->get('jform', [], 'array')['tournament_id'] ?? 0);

        $this->setRedirect(Route::_($tournamentId
            ? 'index.php?option=com_regforms&task=tournament.edit&id=' . $tournamentId
            : 'index.php?option=com_regforms&view=tournaments', false));

        return true;
    }
}
