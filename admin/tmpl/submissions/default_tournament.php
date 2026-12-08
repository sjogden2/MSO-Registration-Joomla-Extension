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
$canDelete = Factory::getApplication()->getIdentity()->authorise('core.delete', 'com_regforms');

$jsConfig = [
    'token' => Session::getFormToken(),
    'siteRoot' => $siteRoot,
    'slug' => $slug,
    'tournamentId' => $tournamentId,
    'formTree' => $this->formTree,
    'canDelete' => $canDelete,
];
$testBadge = '<span class="badge bg-warning text-dark regforms-test-badge" title="Test entry: made while the tournament was a draft">Test</span>';
?>

<div class="row submissions-hierarchy-wrap">
    <div class="col-md-12 submissions-hierarchy-wrap">
        <div id="j-main-container" class="j-main-container submissions-hierarchy">

            <div class="mb-3 d-flex justify-content-end">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnExportCsv">
                    <span class="icon-download" aria-hidden="true"></span> Export CSV
                </button>
            </div>

            <?php if (empty($submissions)) : ?>
                <div class="alert alert-info">
                    <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
                </div>
            <?php else : ?>
              <div class="table-responsive">
                <table class="table table-striped" id="rootSubmissionsTable">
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
                                    <button type="button" class="btn btn-sm btn-link toggle-expand p-0" title="Expand">
                                        <span class="icon-chevron-right toggle-icon" aria-hidden="true"></span>
                                    </button>
                                    <?php if ($sub['isTest']) : ?><?php echo $testBadge; ?><?php endif; ?>
                                </td>
                                <?php
                                $lc = $sub['linkedCompleted'];
                                $le = $sub['linkedExpected'];
                                // Sort key: share completed (per mille); entries with no linked forms sort last when ascending
                                $linkedSort = $le > 0 ? (int) round($lc / $le * 1000) : 2000;
                                ?>
                                <td class="text-center" data-sort="<?php echo $linkedSort; ?>">
                                    <?php if ($le > 0) : ?>
                                        <span class="badge <?php echo $lc < $le ? 'bg-warning text-dark' : 'bg-success'; ?>">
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
                                       target="_blank" class="btn btn-sm btn-outline-primary" title="View Summary">
                                        <span class="icon-external-link" aria-hidden="true"></span>
                                    </a>
                                    <?php if ($canDelete) : ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger delete-entry-btn" data-submission-id="<?php echo (int) $sub['id']; ?>" title="Delete">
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
        <a class="btn btn-primary" id="valuesDialogEdit" href="#" target="_blank" rel="noopener" hidden>
            <span class="icon-external-link" aria-hidden="true"></span> View/Edit
        </a>
        <button type="button" class="btn btn-secondary" id="valuesDialogCloseBtn">Close</button>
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
        <button type="button" class="btn btn-secondary" id="deleteDialogCancel">Cancel</button>
        <button type="button" class="btn btn-danger" id="deleteDialogConfirm">
            <span class="icon-trash" aria-hidden="true"></span> Delete permanently
        </button>
    </div>
</dialog>

<!-- CSV Export Dialog -->
<dialog id="exportDialog" class="regforms-admin-dialog" closedby="any">
    <div class="dialog-header">
        <h5>Export CSV</h5>
        <button type="button" class="btn-close" id="exportDialogClose" aria-label="Close"></button>
    </div>
    <div class="dialog-body">
        <p class="text-muted">Select which forms to include in the export:</p>
        <div id="formTreeContainer"></div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn btn-secondary" id="exportDialogCloseBtn">Cancel</button>
        <button type="button" class="btn btn-primary" id="btnDownloadCsv">
            <span class="icon-download" aria-hidden="true"></span> Download
        </button>
    </div>
</dialog>

<script>
    window.SubmissionsConfig = <?php echo json_encode($jsConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
