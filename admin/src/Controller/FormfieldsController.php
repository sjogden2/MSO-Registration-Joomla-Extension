<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Factory;
use Joomla\CMS\Response\JsonResponse;

class FormfieldsController extends BaseController
{
    /**
     * Reorder fields via AJAX (drag-and-drop in form builder).
     */
    public function reorder(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $input = $app->getInput();
        $fieldIds = $input->get('field_ids', [], 'array');

        $db = Factory::getContainer()->get('DatabaseDriver');

        foreach ($fieldIds as $sortOrder => $fieldId) {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__regforms_form_fields'))
                ->set($db->quoteName('sort_order') . ' = ' . (int) $sortOrder)
                ->where($db->quoteName('id') . ' = ' . (int) $fieldId);
            $db->setQuery($query)->execute();
        }

        echo new JsonResponse(null, 'Fields reordered successfully.');
        $app->close();
    }

    /**
     * Delete a field via AJAX.
     */
    public function deleteField(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $fieldId = $app->getInput()->getInt('field_id', 0);

        if (!$fieldId) {
            echo new JsonResponse(null, 'Invalid field ID.', true);
            $app->close();
            return;
        }

        $table = $this->getModel('Formfield')->getTable();
        $table->delete($fieldId);

        echo new JsonResponse(null, 'Field deleted.');
        $app->close();
    }

    /**
     * Save a single field via AJAX (inline editing in form builder).
     */
    public function saveField(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $data = $app->getInput()->get('jform', [], 'array');

        $model = $this->getModel('Formfield');

        if (!$model->save($data)) {
            echo new JsonResponse(null, $model->getError(), true);
            $app->close();
            return;
        }

        echo new JsonResponse(['id' => $model->getState('formfield.id')], 'Field saved.');
        $app->close();
    }
}
