<?php

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissions\HtmlView $this */

$fields = $this->rootData['fields'] ?? [];
$submissions = $this->rootData['submissions'] ?? [];
$slug = $this->slug;
$siteRoot = $this->siteRoot;
$tournamentId = $this->tournamentId;
// Entries of a hidden tournament cannot be deleted (TournamentLock): no Delete buttons
$canDelete = Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_regforms')
    && $this->tournament->status !== \Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN;

// CSV import: Create and Edit, and not in a hidden tournament (the controller checks both again)
$user = Factory::getApplication()->getIdentity();
$canImport = $user->authorise('core.create', 'com_regforms') && $user->authorise('core.edit', 'com_regforms')
    && $this->tournament->status !== \Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN;

$jsConfig = [
    'token' => Session::getFormToken(),
    'siteRoot' => $siteRoot,
    'slug' => $slug,
    'tournamentId' => $tournamentId,
    'formTree' => $this->formTree,
    'canDelete' => $canDelete,
];
$testBadge = '<span class="badge rf-chip rf-pending regforms-test-badge" title="Test entry: made while the tournament was a draft">Test</span>';
?>

<div class="row submissions-hierarchy-wrap">
    <div class="col-md-12 submissions-hierarchy-wrap">
        <div id="j-main-container" class="j-main-container submissions-hierarchy">

            <div class="mb-3 d-flex justify-content-end gap-2">
                <?php if ($canImport) : ?>
                    <button type="button" class="btn btn-sm rf-btn" id="btnImportCsv">
                        <span class="icon-upload" aria-hidden="true"></span> Import CSV
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-primary" id="btnExportCsv">
                    <span class="icon-download" aria-hidden="true"></span> Export CSV
                </button>
            </div>

            <?php if (empty($submissions)) : ?>
                <div class="alert alert-info">
                    <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
                </div>
            <?php else : ?>
              <div class="table-responsive">
                <table class="table table-striped rf-rows-middle" id="rootSubmissionsTable">
                    <thead>
                        <tr>
                            <th class="w-1"></th>
                            <th scope="col" class="text-center">Linked</th>
                            <?php foreach ($fields as $field) : ?>
                                <th scope="col"><?php echo $this->escape($field->label); ?></th>
                            <?php endforeach; ?>
                            <th scope="col" class="text-center">Sub-forms</th>
                            <th scope="col">Created</th>
                            <th scope="col">Modified</th>
                            <th scope="col" class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($submissions as $sub) : ?>
                            <tr class="submission-row" data-submission-id="<?php echo $sub['id']; ?>" data-uuid="<?php echo $this->escape($sub['uuid']); ?>">
                                <td class="text-center">
                                    <button type="button" class="btn btn-sm btn-link rf-toggle toggle-expand p-0" title="Expand">
                                        <span class="icon-chevron-right toggle-icon" aria-hidden="true"></span>
                                    </button>
                                    <?php if ($sub['isTest']) : ?><?php echo $testBadge; ?><?php endif; ?>
                                </td>
                                <?php
                                $lc = $sub['linkedCompleted'];
                                $le = $sub['linkedExpected'];
                                // Sort key: completed / total, exact. No linked forms = empty key (always sorts last)
                                $linkedSort = $le > 0 ? sprintf('%.6F', $lc / $le) : '';
                                ?>
                                <td class="text-center" data-sort="<?php echo $linkedSort; ?>">
                                    <?php if ($le > 0) : ?>
                                        <span class="badge rf-chip <?php echo $lc < $le ? 'rf-pending' : 'rf-done'; ?>">
                                            <?php echo (int) $lc . '/' . (int) $le; ?>
                                        </span>
                                    <?php else : ?>
                                        <span class="text-muted">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <?php foreach ($fields as $field) : ?>
                                    <td><?php echo $this->escape($sub['values'][$field->label] ?? ''); ?></td>
                                <?php endforeach; ?>
                                <td class="text-center">
                                    <?php if ($sub['subFormCount'] > 0) : ?>
                                        <?php echo (int) $sub['subFormCount']; ?>
                                    <?php else : ?>
                                        <span class="text-muted">0</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small submissions-date" data-sort="<?php echo $this->escape($sub['created']); ?>"><?php echo HTMLHelper::_('date', $sub['created'], Text::_('DATE_FORMAT_LC5')); ?></td>
                                <td class="small submissions-date" data-sort="<?php echo $this->escape($sub['modified']); ?>"><?php echo HTMLHelper::_('date', $sub['modified'], Text::_('DATE_FORMAT_LC5')); ?></td>
                                <td class="text-center">
                                    <a href="<?php echo $this->escape($siteRoot . '/registration/' . urlencode($slug) . '?edit=' . urlencode($sub['uuid'])); ?>"
                                       target="_blank" class="btn btn-sm rf-btn rf-icon-btn" title="View Summary" aria-label="View Summary"></a>
                                    <?php if ($sub['historyCount'] > 0) : ?>
                                        <?php $historyLabel = 'Change history (' . (int) $sub['historyCount'] . ')'; ?>
                                        <button type="button" class="btn btn-sm rf-btn rf-icon-btn history-btn" data-submission-id="<?php echo (int) $sub['id']; ?>" title="<?php echo $historyLabel; ?>" aria-label="<?php echo $historyLabel; ?>">
                                            <span class="icon-clock" aria-hidden="true"></span>
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($canDelete) : ?>
                                        <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn delete-entry-btn" data-submission-id="<?php echo (int) $sub['id']; ?>" title="Delete entry" aria-label="Delete entry">
                                            <span class="icon-trash" aria-hidden="true"></span>
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
              </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Values Dialog -->
<dialog id="valuesDialog" class="regforms-admin-dialog" closedby="any">
    <div class="dialog-header">
        <h5>Field Values</h5>
        <button type="button" class="btn-close" id="valuesDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body" id="valuesDialogBody">
        <div class="text-center"><span class="spinner-border spinner-border-sm"></span> Loading...</div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="valuesDialogCloseBtn">Close</button>
        <a class="btn btn-primary" id="valuesDialogEdit" href="#" target="_blank" rel="noopener" hidden>View/Edit</a>
    </div>
</dialog>

<!-- Change History Dialog (#81) -->
<dialog id="historyDialog" class="regforms-admin-dialog regforms-history-dialog" closedby="any">
    <div class="dialog-header">
        <h5>Change history</h5>
        <button type="button" class="btn-close" id="historyDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body" id="historyDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="historyDialogCloseBtn">Close</button>
    </div>
</dialog>

<!-- Delete Dialog -->
<dialog id="deleteDialog" class="regforms-admin-dialog" closedby="any">
    <div class="dialog-header">
        <h5>Delete entry</h5>
        <button type="button" class="btn-close" id="deleteDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body" id="deleteDialogBody"></div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="deleteDialogCancel">Cancel</button>
        <button type="button" class="btn btn-danger" id="deleteDialogConfirm">
            <span class="icon-trash" aria-hidden="true"></span> Delete permanently
        </button>
    </div>
</dialog>

<?php if ($canImport) : ?>
<!-- CSV Import Dialog -->
<dialog id="importDialog" class="regforms-admin-dialog" closedby="any">
    <form method="post" action="index.php?option=com_regforms" enctype="multipart/form-data">
        <div class="dialog-header">
            <h5>Import CSV</h5>
            <button type="button" class="btn-close" id="importDialogClose" aria-label="Close"></button>
        </div>
        <div class="dialog-body">
            <p class="text-muted">A CSV exported from this component's Export CSV, ideally with “Include import metadata”. Next you check where each column goes, then a preview shows every change before anything is stored. No emails are sent.</p>
            <div class="mb-3">
                <label for="importFileInput" class="form-label">CSV file</label>
                <input type="file" id="importFileInput" name="import_file" accept=".csv,text/csv" class="form-control" required>
            </div>
            <div class="form-check">
                <input type="checkbox" id="importCopies" name="copies" value="1" class="form-check-input">
                <label for="importCopies" class="form-check-label">Insert as new copies</label>
                <div class="form-text">Every entry in the file is added as a new entry with a new UUID (for a file from another tournament, or to copy entries). Without it, an entry whose UUID is in this tournament is updated.</div>
            </div>
            <input type="hidden" name="task" value="submissions.importUpload">
            <input type="hidden" name="tournament_id" value="<?php echo (int) $tournamentId; ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn rf-btn" id="importDialogCloseBtn">Cancel</button>
            <button type="submit" class="btn btn-primary" id="importUploadBtn">
                <span class="icon-upload" aria-hidden="true"></span> Upload
            </button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<!-- CSV Export Dialog -->
<dialog id="exportDialog" class="regforms-admin-dialog" closedby="any">
    <div class="dialog-header">
        <h5>Export CSV</h5>
        <button type="button" class="btn-close" id="exportDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body">
        <p class="text-muted">Select which forms to include in the export:</p>
        <div id="formTreeContainer"></div>
        <hr>
        <div class="form-check">
            <input type="checkbox" id="includeMetadataCheckbox" class="form-check-input">
            <label for="includeMetadataCheckbox" class="form-check-label">
                Include import metadata
            </label>
            <div class="form-text small">
                Adds a codes row plus UUID, Created and Modified columns so the file can be imported again.
                <strong>Each UUID is that entry’s private edit link: keep the file private.</strong>
            </div>
        </div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" id="exportDialogCloseBtn">Cancel</button>
        <button type="button" class="btn btn-primary" id="btnDownloadCsv">
            <span class="icon-download" aria-hidden="true"></span> Download
        </button>
    </div>
</dialog>

<script>
    window.SubmissionsConfig = <?php echo json_encode($jsConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
