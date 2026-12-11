<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\Component\Regforms\Administrator\Service\DefinitionReferences;
use Joomla\Component\Regforms\Administrator\Service\DefinitionSnapshot;
use Joomla\Component\Regforms\Administrator\Service\SaveImpact;
use Joomla\Component\Regforms\Administrator\Service\ShowRuleCheck;
use Joomla\Component\Regforms\Site\Service\TournamentLock;

class FormfieldsController extends BaseController
{
    /**
     * AJAX (POST): what saving the posted editor form would do (SaveImpact; shown before the save).
     */
    public function saveImpact(): void
    {
        SaveImpact::respond('field');
    }

    /**
     * Reorder fields via AJAX (drag-and-drop in form builder).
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
        $fieldIds = $input->get('field_ids', [], 'array');
        try {
            TournamentLock::assertEditableFor(Factory::getContainer()->get('DatabaseDriver'), 'field', ...array_map('intval', $fieldIds));
        } catch (\RuntimeException $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
            $app->close();
            return;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');

        // Show rules (#6): a question may not move above the one its rule depends on
        [, $tournamentId] = $fieldIds ? DefinitionSnapshot::formOfField($db, (int) reset($fieldIds)) : [0, 0];
        $refusals = $tournamentId ? ShowRuleCheck::reorderRefusals($db, $tournamentId, array_map('intval', $fieldIds)) : [];
        if ($refusals) {
            echo new JsonResponse(null, 'The new order was not saved. ' . implode(' ', $refusals), true);
            $app->close();
            return;
        }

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

        if (!Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_regforms')) {
            echo new JsonResponse(null, Text::_('JERROR_ALERTNOAUTHOR'), true);
            Factory::getApplication()->close();
            return;
        }

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $fieldId = $app->getInput()->getInt('field_id', 0);

        if (!$fieldId) {
            echo new JsonResponse(null, 'Invalid field ID.', true);
            $app->close();
            return;
        }
        try {
            TournamentLock::assertEditableFor(Factory::getContainer()->get('DatabaseDriver'), 'field', $fieldId);
        } catch (\RuntimeException $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
            $app->close();
            return;
        }

        // Deleting a field cascades to every saved answer for it, and breaks references to it (schedule
        // field refs, email placeholders and recipients); either one needs an explicit confirmation
        $db = Factory::getContainer()->get('DatabaseDriver');
        $answerCount = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__regforms_submission_values'))
                ->where($db->quoteName('field_id') . ' = ' . $fieldId)
                ->where($db->quoteName('value') . ' != ' . $db->quote(''))
        )->loadResult();
        [, $tournamentId] = DefinitionSnapshot::formOfField($db, $fieldId);
        // Show rules (#6): a question others depend on is not deleted until their rules change
        $dependants = $tournamentId ? ShowRuleCheck::deleteRefusals($db, $tournamentId, [$fieldId]) : [];
        if ($dependants) {
            echo new JsonResponse(['dependants' => $dependants], 'This question was not deleted: other questions are shown only for its answers. '
                . 'Change or remove their show rules first. ' . implode(' ', $dependants), true);
            $app->close();
            return;
        }
        $references = $tournamentId ? (new DefinitionReferences(new DefinitionSnapshot($db, $tournamentId)))->fieldDeletion($fieldId) : [];

        if (($answerCount > 0 || $references) && !$app->getInput()->getBool('confirm_data_loss', false)) {
            echo new JsonResponse(['answerCount' => $answerCount, 'references' => $references, 'needsConfirmation' => true],
                'This field has ' . $answerCount . ' saved answer(s) and ' . count($references) . ' reference(s) that would break.', true);
            $app->close();
            return;
        }

        $table = $this->getModel('Formfield')->getTable();
        if (!$table->delete($fieldId)) {
            echo new JsonResponse(null, 'Delete failed: ' . $table->getError(), true);
            $app->close();
            return;
        }

        echo new JsonResponse(['answersDeleted' => $answerCount], 'Field deleted.');
        $app->close();
    }

    /**
     * Save a single field via AJAX (inline editing in form builder).
     */
    public function saveField(): void
    {
        $this->checkToken();

        if (!Factory::getApplication()->getIdentity()->authorise('core.edit', 'com_regforms')) {
            echo new JsonResponse(null, Text::_('JERROR_ALERTNOAUTHOR'), true);
            Factory::getApplication()->close();
            return;
        }

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $data = $app->getInput()->get('jform', [], 'array');
        // The field's tournament and, for a new or moved field, the target form's (the table checks both too)
        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            if ((int) ($data['id'] ?? 0)) {
                TournamentLock::assertEditableFor($db, 'field', (int) $data['id']);
            }
            if ((int) ($data['form_definition_id'] ?? 0)) {
                TournamentLock::assertEditableFor($db, 'form', (int) $data['form_definition_id']);
            }
        } catch (\RuntimeException $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
            $app->close();
            return;
        }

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
