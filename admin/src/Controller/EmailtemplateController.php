<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Factory;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Regforms\Site\Service\TournamentLock;

class EmailtemplateController extends FormController
{
    protected $text_prefix = 'COM_REGFORMS_EMAILTEMPLATE';

    public function getModel($name = 'Emailtemplate', $prefix = 'Administrator', $config = ['ignore_request' => true])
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
     * Delete an email template via AJAX.
     */
    public function deleteTemplate(): void
    {
        RegformsHelper::requireJsonToken();

        if (!Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_regforms')) {
            echo new JsonResponse(null, Text::_('JERROR_ALERTNOAUTHOR'), true);
            Factory::getApplication()->close();
            return;
        }

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $templateId = $app->getInput()->getInt('template_id', 0);

        if (!$templateId) {
            echo new JsonResponse(null, Text::_('COM_REGFORMS_GONE_TEMPLATE'), true);
            $app->close();
            return;
        }

        try {
            TournamentLock::assertEditableFor(Factory::getContainer()->get('DatabaseDriver'), 'template', $templateId);
        } catch (\RuntimeException $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
            $app->close();
            return;
        }

        $table = $this->getModel('Emailtemplate')->getTable();
        if (!$table->delete($templateId)) {
            echo new JsonResponse(null, $table->getError() ?: Text::_('COM_REGFORMS_GONE_TEMPLATE'), true);
            $app->close();
            return;
        }

        echo new JsonResponse(null, Text::_('COM_REGFORMS_TEMPLATE_DELETED'));
        $app->close();
    }

    /**
     * Duplicate an email template via AJAX.
     */
    public function duplicateTemplate(): void
    {
        RegformsHelper::requireJsonToken();

        if (!Factory::getApplication()->getIdentity()->authorise('core.create', 'com_regforms')) {
            echo new JsonResponse(null, Text::_('JERROR_ALERTNOAUTHOR'), true);
            Factory::getApplication()->close();
            return;
        }

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $templateId = $app->getInput()->getInt('template_id', 0);

        if (!$templateId) {
            echo new JsonResponse(null, Text::_('COM_REGFORMS_GONE_TEMPLATE'), true);
            $app->close();
            return;
        }

        try {
            TournamentLock::assertEditableFor(Factory::getContainer()->get('DatabaseDriver'), 'template', $templateId);
            $model = $this->getModel('Emailtemplate');
            $newId = $model->duplicate($templateId);

            echo new JsonResponse(['newId' => $newId], Text::_('COM_REGFORMS_TEMPLATE_DUPLICATED'));
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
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
