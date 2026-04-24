<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Factory;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Site\Service\SubmissionTree;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseInterface;

class SubmissionsController extends AdminController
{
    protected $text_prefix = 'COM_REGFORMS_SUBMISSIONS';

    public function getModel($name = 'Submission', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * AJAX: Get children of a submission (sub-form groups + linked form status).
     */
    public function getChildren(): void
    {
        Session::checkToken('get') or die('Invalid Token');

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $submissionId = $app->getInput()->getInt('submission_id', 0);

        try {
            /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionsModel $model */
            $model = $this->getModel('Submissions');
            $data = $model->getSubmissionChildren($submissionId);
            echo new JsonResponse($data);
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * AJAX: Get field values for a single submission (linked form dialog).
     */
    public function getFieldValues(): void
    {
        Session::checkToken('get') or die('Invalid Token');

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $submissionId = $app->getInput()->getInt('submission_id', 0);

        try {
            /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionsModel $model */
            $model = $this->getModel('Submissions');
            $data = $model->getSubmissionFieldValues($submissionId);
            echo new JsonResponse($data);
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * AJAX: An entry's answer history, newest first (#81). Read-only.
     */
    public function getHistory(): void
    {
        Session::checkToken('get') or die('Invalid Token');

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');

        try {
            /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionsModel $model */
            $model = $this->getModel('Submissions');
            echo new JsonResponse($model->getHistory($app->getInput()->getInt('submission_id', 0)));
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * AJAX: What deleting a submission would remove ([form title => count], the entry included).
     */
    public function deleteEntryPreview(): void
    {
        Session::checkToken('get') or die('Invalid Token');
        $this->deleteEndpoint(fn (SubmissionTree $tree, int $id) => ['summary' => $tree->deletionSummary($id)]);
    }

    /**
     * AJAX (POST): Delete a submission (root, sub-form entry or linked form) with everything under it.
     */
    public function deleteEntry(): void
    {
        Session::checkToken('post') or die('Invalid Token');
        $this->deleteEndpoint(fn (SubmissionTree $tree, int $id) => ['deleted' => $tree->delete([$id])]);
    }

    /**
     * Shared checks for the delete endpoints: core.delete, existing submission; JSON response.
     */
    private function deleteEndpoint(callable $action): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');

        try {
            if (!$app->getIdentity()->authorise('core.delete', 'com_regforms')) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'));
            }
            $id = $app->getInput()->getInt('submission_id', 0);
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $exists = (int) $db->setQuery(
                $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__regforms_submissions'))
                    ->where($db->quoteName('id') . ' = ' . $id)
            )->loadResult();
            if (!$exists) {
                throw new \RuntimeException('Submission not found.');
            }
            TournamentLock::assertEditableFor($db, 'submission', $id);
            echo new JsonResponse($action(new SubmissionTree($db), $id));
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * AJAX: Get form tree for a tournament (CSV export dialog).
     */
    public function getFormTree(): void
    {
        Session::checkToken('get') or die('Invalid Token');

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $tournamentId = $app->getInput()->getInt('tournament_id', 0);

        try {
            /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionsModel $model */
            $model = $this->getModel('Submissions');
            $data = $model->getFormTree($tournamentId);
            echo new JsonResponse($data);
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * Export submissions for a tournament as CSV.
     */
    public function exportCsv(): void
    {
        Session::checkToken('post') or die('Invalid Token');

        $app = Factory::getApplication();
        $tournamentId = $app->getInput()->getInt('tournament_id', 0);
        $formIdsRaw = $app->getInput()->getString('form_ids', '');
        $includeMetadata = (bool) $app->getInput()->getInt('include_metadata', 0);

        if (!$tournamentId) {
            $app->enqueueMessage('No tournament specified.', 'error');
            $this->setRedirect('index.php?option=com_regforms&view=submissions');
            return;
        }

        $selectedFormIds = [];
        if (!empty($formIdsRaw)) {
            $decoded = json_decode($formIdsRaw, true);
            if (is_array($decoded)) {
                $selectedFormIds = array_map('intval', $decoded);
            }
        }

        /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionsModel $model */
        $model = $this->getModel('Submissions');
        $export = $model->getExportData($tournamentId, $selectedFormIds, $includeMetadata);
        $columns = $export['columns'] ?? [];
        $rows = $export['rows'] ?? [];

        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="submissions-' . $tournamentId . '.csv"');

        $output = fopen('php://output', 'w');

        if (!empty($columns)) {
            // Row 0 (metadata mode only): machine-readable tokens for import auto-map
            if ($includeMetadata) {
                $tokenRow = [];
                foreach ($columns as $col) {
                    $tokenRow[] = $col['token'] ?? '';
                }
                fputcsv($output, $tokenRow);
            }

            // Row 1: form names — only in the first column for each form
            $formNameRow = [];
            $lastFormTitle = null;
            foreach ($columns as $col) {
                if ($col['formTitle'] !== $lastFormTitle) {
                    $formNameRow[] = $col['formTitle'];
                    $lastFormTitle = $col['formTitle'];
                } else {
                    $formNameRow[] = '';
                }
            }
            fputcsv($output, array_map([self::class, 'csvSafe'], $formNameRow));

            // Row 2: field labels
            $fieldLabelRow = [];
            foreach ($columns as $col) {
                $fieldLabelRow[] = $col['fieldLabel'];
            }
            fputcsv($output, array_map([self::class, 'csvSafe'], $fieldLabelRow));

            // Data rows
            foreach ($rows as $row) {
                fputcsv($output, array_map([self::class, 'csvSafe'], $row));
            }
        }

        fclose($output);
        $app->close();
    }

    /**
     * Neutralise spreadsheet formulas: a cell starting with = @ tab or CR, or with + / - followed by
     * anything other than a plain number or phone number, is prefixed with an apostrophe so
     * Excel/Sheets show it as text instead of evaluating submitted data.
     */
    public static function csvSafe(mixed $value): string
    {
        $value = (string) $value;
        if ($value === '') {
            return $value;
        }

        $first = $value[0];
        if (in_array($first, ['=', '@', "\t", "\r"], true)
            || (in_array($first, ['+', '-'], true) && !preg_match('/^[+-][\d\s().-]*$/', $value))) {
            return "'" . $value;
        }

        return $value;
    }
}
