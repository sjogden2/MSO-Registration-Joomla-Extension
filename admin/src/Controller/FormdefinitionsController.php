<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Service\DefinitionReferences;
use Joomla\Component\Regforms\Administrator\Service\DefinitionSnapshot;
use Joomla\Component\Regforms\Administrator\Service\SaveImpact;
use Joomla\Component\Regforms\Administrator\Service\TeamRegistrations;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseInterface;

class FormdefinitionsController extends BaseController
{
    /**
     * AJAX (POST): what saving the posted editor form would do (SaveImpact; shown before the save).
     */
    public function saveImpact(): void
    {
        SaveImpact::respond('form');
    }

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
        try {
            TournamentLock::assertEditableFor(Factory::getContainer()->get('DatabaseDriver'), 'form', ...array_map('intval', $formDefIds));
        } catch (\RuntimeException $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
            $app->close();
            return;
        }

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

    /**
     * AJAX (GET + token): per team, the events its students registered for (TeamRegistrations), for the
     * block-event counts in the form-definition editor. Field ids are the editor's current selections.
     */
    public function teamRegistrations(): void
    {
        Session::checkToken('get') or die('Invalid Token');
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $input = $app->getInput();
        try {
            echo new JsonResponse(TeamRegistrations::forForm(Factory::getContainer()->get(DatabaseInterface::class),
                $input->getInt('form_id', 0), $input->getInt('team_field_id', 0), $input->getInt('events_field_id', 0)));
        } catch (\InvalidArgumentException $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        } catch (\Throwable $e) {
            echo new JsonResponse(null, 'Registered teams could not be read (reference ' . ErrorLog::error('Team registrations could not be read', $e) . ').', true);
        }
        $app->close();
    }

    /**
     * AJAX: what deleting a form removes (it and the forms beneath it: fields, email templates, entries)
     * and which references from the rest of the tournament would break.
     */
    public function deleteFormPreview(): void
    {
        Session::checkToken('get') or die('Invalid Token');
        $this->deleteFormEndpoint(fn (DefinitionReferences $refs, int $formId, DatabaseInterface $db) => $refs->formDeletion($formId, $db));
    }

    /**
     * AJAX (POST): delete a form with everything beneath it. The posted confirm_title must equal the
     * form's title exactly (the dialog asks the admin to type it).
     */
    public function deleteForm(): void
    {
        Session::checkToken('post') or die('Invalid Token');
        $this->deleteFormEndpoint(function (DefinitionReferences $refs, int $formId, DatabaseInterface $db) {
            $preview = $refs->formDeletion($formId, $db);
            if ($preview['refusals']) {
                throw new \RuntimeException('Nothing was deleted: questions outside this form are shown only for answers to its questions. '
                    . 'Change or remove their show rules first. ' . implode(' ', $preview['refusals']));
            }
            if (Factory::getApplication()->getInput()->getString('confirm_title', '') !== $preview['title']) {
                throw new \RuntimeException('The typed title does not match the form\'s title; nothing was deleted.');
            }
            // Child forms, fields, email templates, entries and answers go by ON DELETE CASCADE
            $db->setQuery($db->getQuery(true)
                ->delete($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('id') . ' = ' . $formId))->execute();

            return ['deleted' => $preview['counts']];
        });
    }

    /** Shared checks for the form delete endpoints: core.delete, existing form, tournament not hidden. */
    private function deleteFormEndpoint(callable $action): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');

        try {
            if (!$app->getIdentity()->authorise('core.delete', 'com_regforms')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $formId = $app->getInput()->getInt('form_id', 0);
            $tournamentId = DefinitionSnapshot::tournamentOfForm($db, $formId);
            if (!$tournamentId) {
                throw new \RuntimeException('Form not found.');
            }
            TournamentLock::assertEditable($db, $tournamentId);
            echo new JsonResponse($action(new DefinitionReferences(new DefinitionSnapshot($db, $tournamentId)), $formId, $db));
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }
}
