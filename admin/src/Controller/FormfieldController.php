<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;

class FormfieldController extends FormController
{
    protected $text_prefix = 'COM_REGFORMS_FORMFIELD';

    public function getModel($name = 'Formfield', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    protected function getRedirectToItemAppend($recordId = null, $urlVar = 'id')
    {
        $append = parent::getRedirectToItemAppend($recordId, $urlVar);
        $formDefId = Factory::getApplication()->getInput()->getInt('form_definition_id', 0);

        if ($formDefId) {
            $append .= '&form_definition_id=' . $formDefId;
        }

        return $append;
    }

    protected function getRedirectToListAppend()
    {
        $formDefId = Factory::getApplication()->getInput()->getInt('form_definition_id', 0);

        // Redirect back to the form definition editor instead of a list view
        if ($formDefId) {
            return '';
        }

        return parent::getRedirectToListAppend();
    }

    /**
     * Override to redirect back to form definition editor on save/cancel.
     */
    protected function postSaveHook($model, $validData = [])
    {
        // Only redirect to parent on "Save & Close", not on "Save" (apply)
        if ($this->getTask() === 'apply') {
            return;
        }

        $formDefId = $validData['form_definition_id'] ?? Factory::getApplication()->getInput()->getInt('form_definition_id', 0);

        if ($formDefId) {
            $this->setRedirect(
                Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . $formDefId, false)
            );
        }
    }

    /**
     * Close returns to the form definition editor, after Joomla's standard cancel.
     */
    public function cancel($key = null)
    {
        // Token check, edit-id release and clearing the rejected-save input
        if (!parent::cancel($key)) {
            return false;
        }

        $formDefId = Factory::getApplication()->getInput()->getInt('form_definition_id', 0);

        if ($formDefId) {
            $this->setRedirect(
                Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . $formDefId, false)
            );
        }

        return true;
    }
}
