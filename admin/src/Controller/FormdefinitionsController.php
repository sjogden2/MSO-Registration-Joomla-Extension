<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Response\JsonResponse;

class FormdefinitionsController extends BaseController
{
    /**
     * Reorder form definitions via AJAX (drag-and-drop in tournament editor).
     */
    public function reorder(): void
    {
        $this->checkToken();

        if (!Factory::getApplication()->getIdentity()->authorise('core.edit', 'com_regforms')) {
            echo new JsonResponse(null, Text::_('JERROR_ALERTNOAUTHOR'), true);
            Factory::getApplication()->close();
            return;
        }

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $input = $app->getInput();
        $formDefIds = $input->get('form_def_ids', [], 'array');

        $db = Factory::getContainer()->get('DatabaseDriver');

        foreach ($formDefIds as $sortOrder => $formDefId) {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__regforms_form_definitions'))
                ->set($db->quoteName('sort_order') . ' = ' . (int) $sortOrder)
                ->where($db->quoteName('id') . ' = ' . (int) $formDefId);
            $db->setQuery($query)->execute();
        }

        echo new JsonResponse(null, 'Form definitions reordered successfully.');
        $app->close();
    }
}
