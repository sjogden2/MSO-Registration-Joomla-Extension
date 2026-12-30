<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Model\SubmissionimportModel;
use Joomla\Component\Regforms\Administrator\Service\CsvCells;
use Joomla\Component\Regforms\Administrator\Service\CsvImportFile;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\BounceCheck;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\EmailLog;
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
     * AJAX: An entry's email log, newest first (plan Phase 7, U8). Read-only.
     */
    public function getEmails(): void
    {
        Session::checkToken('get') or die('Invalid Token');

        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        try {
            echo new JsonResponse((new EmailLog(Factory::getContainer()->get(DatabaseInterface::class)))->forEntry($app->getInput()->getInt('submission_id', 0)));
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }
        $app->close();
    }

    /**
     * Check now (plan Phase 12 step 5): read the bounce mailbox once, as the cron URL does, then back to the page with
     * what it found. Needs Edit (a bounce can send its template's notice). Site-wide, like the cron URL: BounceCheck
     * leaves the mail of hidden tournaments alone.
     */
    public function checkBounces(): void
    {
        $this->checkToken();
        $app = Factory::getApplication();
        $input = $app->getInput();
        $rootFormId = $input->getInt('root_form_id', 0);
        $back = Route::_('index.php?option=com_regforms&view=submissions&tournament_id=' . $input->getInt('tournament_id', 0)
            . ($rootFormId ? '&root_form_id=' . $rootFormId : ''), false);
        if (!$app->getIdentity()->authorise('core.edit', 'com_regforms')) {
            $this->setRedirect($back, Text::_('JLIB_APPLICATION_ERROR_EDIT_NOT_PERMITTED'), 'error');

            return;
        }
        try {
            $result = (new BounceCheck(Factory::getContainer()->get(DatabaseInterface::class), ComponentHelper::getParams('com_regforms')))->run();
        } catch (\Throwable $e) {
            $result = ['status' => BounceCheck::ERROR, 'message' => 'The bounce check failed (ref ' . ErrorLog::error('Check now failed', $e) . ').'];
        }
        $this->setRedirect($back, $result['message'], match ($result['status']) {
            BounceCheck::OK => 'message',
            BounceCheck::ERROR => 'error',
            default => 'warning',
        });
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
     * AJAX (POST): Delete a submission (division entry, sub-form entry or linked form) with everything under it.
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
                fputcsv($output, array_map([self::class, 'csvSafe'], array_column($columns, 'token')));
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
     * CSV import (tech_docs/ADMIN.md "CSV import"): every step needs Create and Edit, and the tournament must not be
     * hidden. Returns the tournament id, or redirects with the reason and returns 0.
     */
    private function importAllowed(): int
    {
        $this->checkToken();
        $app = Factory::getApplication();
        $tournamentId = $app->getInput()->getInt('tournament_id', 0);
        $back = 'index.php?option=com_regforms&view=submissions&tournament_id=' . $tournamentId;
        $user = $app->getIdentity();
        if (!$user->authorise('core.create', 'com_regforms') || !$user->authorise('core.edit', 'com_regforms')) {
            $this->setRedirect($back, Text::_('JLIB_APPLICATION_ERROR_CREATE_RECORD_NOT_PERMITTED'), 'error');
            return 0;
        }
        try {
            TournamentLock::assertEditable(Factory::getContainer()->get(DatabaseInterface::class), $tournamentId);
        } catch (\RuntimeException $e) {
            $this->setRedirect($back, $e->getMessage(), 'error');
            return 0;
        }

        return $tournamentId;
    }

    private function importModel(): SubmissionimportModel
    {
        return $this->getModel('Submissionimport', 'Administrator', ['ignore_request' => true]);
    }

    private function importPage(int $tournamentId, string $layout): string
    {
        return 'index.php?option=com_regforms&view=submissionimport&layout=' . $layout . '&tournament_id=' . $tournamentId;
    }

    /** Upload: read and check the file, stage it, open the map screen. */
    public function importUpload(): void
    {
        if (!$tournamentId = $this->importAllowed()) {
            return;
        }
        $back = 'index.php?option=com_regforms&view=submissions&tournament_id=' . $tournamentId;
        $file = $this->input->files->get('import_file', null, 'raw');
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            $this->setRedirect($back, 'The file is larger than this server accepts for uploads (' . ini_get('upload_max_filesize') . ').', 'error');
            return;
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            $this->setRedirect($back, 'Choose a CSV file to import.', 'error');
            return;
        }
        if ((int) $file['size'] > CsvImportFile::MAX_BYTES) {
            $this->setRedirect($back, 'The file is larger than 4 MB. Import it in parts (export fewer forms).', 'error');
            return;
        }
        $text = (string) file_get_contents($file['tmp_name']);
        try {
            CsvImportFile::parse($text);
        } catch (\InvalidArgumentException $e) {
            $this->setRedirect($back, $e->getMessage(), 'error');
            return;
        }
        $this->importModel()->stage($tournamentId, [
            'name' => basename((string) ($file['name'] ?? 'import.csv')),
            'text' => $text,
            'copies' => (bool) $this->input->getInt('copies', 0),
        ]);
        $this->setRedirect($this->importPage($tournamentId, 'map'));
    }

    /** Map: keep the admin's column choices, open the preview. */
    public function importMap(): void
    {
        if (!$tournamentId = $this->importAllowed()) {
            return;
        }
        $model = $this->importModel();
        $staged = $model->staged($tournamentId);
        if (!$staged) {
            $this->setRedirect('index.php?option=com_regforms&view=submissions&tournament_id=' . $tournamentId, 'No file to import: upload it again.', 'warning');
            return;
        }
        $choices = array_map('strval', (array) $this->input->get('target', [], 'array'));
        $staged['choices'] = $choices;
        try {
            $model->mapping($tournamentId, $staged);
        } catch (\InvalidArgumentException $e) {
            $this->setRedirect($this->importPage($tournamentId, 'map'), $e->getMessage(), 'error');
            return;
        }
        $model->stage($tournamentId, $staged);
        $this->setRedirect($this->importPage($tournamentId, 'preview'));
    }

    /** Import: the same pass as the preview, committed when nothing refuses and it matches the preview. */
    public function importCommit(): void
    {
        if (!$tournamentId = $this->importAllowed()) {
            return;
        }
        $model = $this->importModel();
        $staged = $model->staged($tournamentId);
        $back = 'index.php?option=com_regforms&view=submissions&tournament_id=' . $tournamentId;
        if (!$staged) {
            $this->setRedirect($back, 'No file to import: upload it again.', 'warning');
            return;
        }
        try {
            $run = $model->run($tournamentId, $staged, true, (bool) $this->input->getInt('bypass', 0), $this->input->getString('fingerprint', ''));
        } catch (ValidationException|\RuntimeException $e) {
            $this->setRedirect($this->importPage($tournamentId, 'preview'), $e->getMessage(), 'error');
            return;
        }
        $result = $run['result'];
        if (!$result || !$result['committed']) {
            $why = !$result || array_filter($result['problems'], fn ($p) => !$p['bypassable'])
                ? 'Nothing was imported: the file has problems that stop the import.'
                : (!$this->input->getInt('bypass', 0) && $result['problems']
                    ? 'Nothing was imported: tick "Import anyway" to import with the answer problems listed.'
                    : 'Nothing was imported: the entries changed since the preview. Check the preview again.');
            $this->setRedirect($this->importPage($tournamentId, 'preview'), $why, 'warning');
            return;
        }
        $model->clear($tournamentId);
        $sum = ['create' => 0, 'update' => 0, 'unchanged' => 0];
        foreach ($result['counts'] as $c) {
            foreach ($sum as $k => $n) {
                $sum[$k] = $n + ($c[$k] ?? 0);
            }
        }
        $this->setRedirect($back, sprintf('Imported %s: %d new entries, %d changed, %d unchanged%s. No emails were sent.',
            $staged['name'], $sum['create'], $sum['update'], $sum['unchanged'],
            $result['removedByRules'] ? '; ' . $result['removedByRules'] . ' answers removed by show rules' : ''));
    }

    /** Cancel: forget the staged file. */
    public function importCancel(): void
    {
        $this->checkToken();
        $tournamentId = $this->input->getInt('tournament_id', 0);
        $this->importModel()->clear($tournamentId);
        $this->setRedirect('index.php?option=com_regforms&view=submissions&tournament_id=' . $tournamentId);
    }

    /** The export's formula guard (CsvCells::guard()). */
    public static function csvSafe(mixed $value): string
    {
        return CsvCells::guard($value);
    }
}
