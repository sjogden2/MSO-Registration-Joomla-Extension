<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissionimport\HtmlView $this */

$stash = $this->stash;
$plan = $stash['plan'] ?? [];
$counts = $plan['counts'] ?? ['create' => 0, 'update' => 0, 'skip' => 0, 'unchanged' => 0];
$errors = $plan['errors'] ?? [];
$warnings = $plan['warnings'] ?? [];
$entries = $plan['submissions'] ?? [];
$unmappedColumns = $stash['unmappedColumns'] ?? [];
$unmappedTargetFields = $stash['unmappedTargetFields'] ?? [];
$options = $stash['options'] ?? [];
$filename = $stash['filename'] ?? '';
$catalog = $this->targetCatalog;
$hasErrors = !empty($errors) || array_filter($entries, fn($e) => !empty($e['errors']));

$emailCount = (int) ($counts['create'] ?? 0) + (int) ($counts['update'] ?? 0);
$emailThresholdNeeded = $emailCount > 25;

// Build a label lookup: formDefId => fieldId => ['label' => ..., 'fieldType' => ...]
$labelByForm = [];
$formMeta = [];
foreach ($catalog as $form) {
    $formMeta[(int) $form['id']] = $form;
    foreach ($form['fields'] as $field) {
        $labelByForm[(int) $form['id']][(int) $field['id']] = [
            'label' => $field['label'],
            'fieldType' => $field['fieldType'],
        ];
    }
}

// Group entries into a tree by csvUuid -> child entries.
$entryByUuid = [];
foreach ($entries as $i => $e) {
    $entryByUuid[$e['csvUuid']] = $i;
}
$childrenOf = [];
$rootIndices = [];
foreach ($entries as $i => $e) {
    if ($e['isRoot'] || empty($e['parentCsvUuid']) || !isset($entryByUuid[$e['parentCsvUuid']])) {
        $rootIndices[] = $i;
    } else {
        $childrenOf[$e['parentCsvUuid']][] = $i;
    }
}

$badgeFor = static function (string $action): string {
    return match ($action) {
        'create'    => 'bg-success',
        'update'    => 'bg-primary',
        'skip'      => 'bg-secondary',
        'unchanged' => 'bg-light text-dark',
        default     => 'bg-light text-dark',
    };
};

$view = $this;
$renderEntry = null;
$renderEntry = function (int $entryIdx, int $depth = 0) use (
    &$renderEntry, $entries, $childrenOf, $labelByForm, $formMeta, $badgeFor, $view
) {
    $entry = $entries[$entryIdx];
    $formId = (int) $entry['formDefId'];
    $fieldsForForm = $labelByForm[$formId] ?? [];
    $hasIssues = !empty($entry['errors']) || !empty($entry['warnings']);
    $detailsOpen = $hasIssues || $entry['action'] === 'skip';
    $values = $entry['values'] ?? [];
    ?>
    <details class="import-entry mb-2" style="margin-left: <?php echo $depth * 18; ?>px;" <?php echo $detailsOpen ? 'open' : ''; ?>>
        <summary class="d-flex align-items-center gap-2 py-1">
            <span class="badge <?php echo $badgeFor($entry['action']); ?>"><?php echo $view->escape(ucfirst($entry['action'])); ?></span>
            <strong><?php echo $view->escape($entry['formTitle'] ?: ('formDefId ' . $formId)); ?></strong>
            <code class="small text-muted"><?php echo $view->escape($entry['csvUuid']); ?></code>
            <?php if (!empty($entry['errors'])) : ?>
                <span class="badge bg-danger"><?php echo count($entry['errors']); ?> error<?php echo count($entry['errors']) > 1 ? 's' : ''; ?></span>
            <?php endif; ?>
            <?php if (!empty($entry['warnings'])) : ?>
                <span class="badge bg-warning text-dark"><?php echo count($entry['warnings']); ?> warning<?php echo count($entry['warnings']) > 1 ? 's' : ''; ?></span>
            <?php endif; ?>
        </summary>
        <div class="ms-3 mt-1 small">
            <?php if (!empty($entry['errors'])) : ?>
                <ul class="mb-1 text-danger small">
                    <?php foreach ($entry['errors'] as $err) : ?>
                        <li><?php echo $view->escape($err); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!empty($entry['warnings'])) : ?>
                <ul class="mb-1 text-warning small">
                    <?php foreach ($entry['warnings'] as $w) : ?>
                        <li><?php echo $view->escape($w); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!empty($values)) : ?>
                <table class="table table-sm table-bordered mb-2" style="max-width: 720px;">
                    <tbody>
                        <?php foreach ($values as $fieldId => $value) :
                            $meta = $fieldsForForm[(int) $fieldId] ?? null;
                            if (!$meta) continue;
                            $val = (string) $value;
                            $isEmpty = trim($val) === '';
                        ?>
                            <tr>
                                <th class="bg-light" style="width: 35%;"><?php echo $view->escape($meta['label']); ?></th>
                                <td class="<?php echo $isEmpty ? 'text-muted fst-italic' : ''; ?>">
                                    <?php echo $isEmpty ? '(empty)' : nl2br($view->escape($val)); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else : ?>
                <p class="text-muted small mb-2">No mapped field values for this submission.</p>
            <?php endif; ?>
        </div>
    </details>
    <?php
    foreach ($childrenOf[$entry['csvUuid']] ?? [] as $childIdx) {
        $renderEntry($childIdx, $depth + 1);
    }
};
?>

<div class="row">
    <div class="col-md-12">
        <div id="j-main-container" class="j-main-container">

            <div class="alert alert-info d-flex justify-content-between align-items-start gap-3">
                <div>
                    <strong>File:</strong> <?php echo $this->escape($filename); ?><br>
                    <strong>Options:</strong>
                    Force insert as new = <?php echo !empty($options['forceInsertAsNew']) ? 'yes' : 'no'; ?>;
                    Send emails = <?php echo !empty($options['sendEmails']) ? 'yes' : 'no'; ?>
                </div>
                <a class="btn btn-sm btn-outline-secondary"
                   href="index.php?option=com_regforms&amp;view=submissionimport&amp;stage=map&amp;tournament_id=<?php echo (int) $this->tournamentId; ?>">
                    Back to mapping
                </a>
            </div>

            <div class="card mb-3">
                <div class="card-header"><strong>Summary</strong></div>
                <div class="card-body">
                    <ul class="list-inline mb-0">
                        <li class="list-inline-item"><span class="badge bg-success"><?php echo (int) $counts['create']; ?></span> new submissions</li>
                        <li class="list-inline-item"><span class="badge bg-primary"><?php echo (int) $counts['update']; ?></span> updates</li>
                        <li class="list-inline-item"><span class="badge bg-secondary"><?php echo (int) $counts['skip']; ?></span> skipped</li>
                        <li class="list-inline-item"><span class="badge bg-light text-dark"><?php echo (int) ($counts['unchanged'] ?? 0); ?></span> unchanged</li>
                        <li class="list-inline-item"><span class="badge bg-warning text-dark"><?php echo count($warnings) + count(array_filter($entries, fn($e) => !empty($e['warnings']))); ?></span> warnings</li>
                        <li class="list-inline-item"><span class="badge bg-danger"><?php echo count($errors); ?></span> errors</li>
                    </ul>
                </div>
            </div>

            <?php if (!empty($errors)) : ?>
                <div class="alert alert-danger">
                    <strong>Errors</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach ($errors as $err) : ?>
                            <li><?php echo $this->escape($err); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (!empty($warnings)) : ?>
                <div class="alert alert-warning">
                    <strong>Warnings</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach (array_unique($warnings) as $w) : ?>
                            <li><?php echo $this->escape($w); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (!empty($unmappedColumns)) : ?>
                <div class="alert alert-warning">
                    <strong>Unmapped CSV columns (will be ignored):</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach ($unmappedColumns as $col) : ?>
                            <li>
                                <?php echo $this->escape($col['fieldLabel'] ?? '(no label)'); ?>
                                <code><?php echo $this->escape($col['token'] ?? ''); ?></code>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (!empty($unmappedTargetFields)) : ?>
                <details class="mb-3">
                    <summary>Target fields not covered by any CSV column (<?php echo count($unmappedTargetFields); ?>)</summary>
                    <ul class="mt-2">
                        <?php foreach ($unmappedTargetFields as $tf) : ?>
                            <li>
                                <?php echo $this->escape($tf['formTitle']); ?> &rarr;
                                <?php echo $this->escape($tf['fieldLabel']); ?>
                                <?php if (!empty($tf['required'])) : ?>
                                    <span class="badge bg-warning text-dark">required</span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="text-muted small">For new inserts these fields will be empty. For updates the existing value is left untouched.</p>
                </details>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-header"><strong>Per-submission preview</strong></div>
                <div class="card-body">
                    <?php if (empty($entries)) : ?>
                        <p class="text-muted mb-0">No submissions detected in the CSV.</p>
                    <?php else : ?>
                        <div class="mb-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="btnExpandAll">Expand all</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="btnCollapseAll">Collapse all</button>
                        </div>
                        <div id="importPreviewAccordion">
                            <?php foreach ($rootIndices as $rootIdx) : ?>
                                <?php $renderEntry($rootIdx, 0); ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <form method="post" action="index.php" id="importCommitForm" class="mb-3">
                <input type="hidden" name="option" value="com_regforms">
                <input type="hidden" name="task" value="submissions.importCommit">
                <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
                <input type="hidden" name="<?php echo Session::getFormToken(); ?>" value="1">
                <input type="hidden" name="dry_run" id="commitDryRun" value="0">

                <div class="card">
                    <div class="card-body">
                        <div class="form-check mb-2">
                            <input type="checkbox" class="form-check-input" id="sendEmailsConfirm" name="send_emails" value="1"
                                <?php echo !empty($options['sendEmails']) ? 'checked' : ''; ?>>
                            <label for="sendEmailsConfirm" class="form-check-label">
                                Send emails after import
                                <span class="text-muted small">
                                    (<?php echo $emailCount; ?> submission<?php echo $emailCount === 1 ? '' : 's'; ?> would trigger
                                    <code>on_submit</code> / <code>on_edit</code> templates)
                                </span>
                            </label>
                        </div>

                        <?php if ($emailThresholdNeeded) : ?>
                            <div class="form-check mb-2" id="emailThresholdConfirmRow">
                                <input type="checkbox" class="form-check-input" id="emailThresholdConfirm" name="email_threshold_confirmed" value="1">
                                <label for="emailThresholdConfirm" class="form-check-label">
                                    I confirm I want to send <?php echo $emailCount; ?> emails (threshold confirmation)
                                </label>
                            </div>
                        <?php endif; ?>

                        <?php if ($hasErrors) : ?>
                            <div class="form-check mb-2">
                                <input type="checkbox" class="form-check-input" id="bypassValidationConfirm" name="bypass_validation" value="1">
                                <label for="bypassValidationConfirm" class="form-check-label">
                                    Bypass validation errors and commit anyway
                                </label>
                            </div>
                        <?php endif; ?>

                        <button type="submit" class="btn btn-primary" id="commitBtn"
                                <?php echo $hasErrors ? 'disabled' : ''; ?>>
                            Commit Import
                        </button>
                        <button type="button" class="btn btn-outline-info" id="dryRunBtn"
                                title="Run all the same writes inside a transaction and roll back. No data is changed.">
                            Dry run (validate only)
                        </button>
                    </div>
                </div>
            </form>

            <form method="post" action="index.php" class="d-inline">
                <input type="hidden" name="option" value="com_regforms">
                <input type="hidden" name="task" value="submissions.importCancel">
                <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
                <input type="hidden" name="<?php echo Session::getFormToken(); ?>" value="1">
                <button type="submit" class="btn btn-outline-secondary">Cancel</button>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var commitBtn = document.getElementById('commitBtn');
    var dryRunBtn = document.getElementById('dryRunBtn');
    var dryRunInput = document.getElementById('commitDryRun');
    var bypass = document.getElementById('bypassValidationConfirm');
    var sendEmails = document.getElementById('sendEmailsConfirm');
    var thresholdRow = document.getElementById('emailThresholdConfirmRow');
    var thresholdConfirm = document.getElementById('emailThresholdConfirm');
    var hasErrors = <?php echo $hasErrors ? 'true' : 'false'; ?>;
    var emailThresholdNeeded = <?php echo $emailThresholdNeeded ? 'true' : 'false'; ?>;

    function refreshCommitState() {
        if (!commitBtn) return;
        var blocked = false;
        if (hasErrors && (!bypass || !bypass.checked)) blocked = true;
        if (emailThresholdNeeded && sendEmails && sendEmails.checked) {
            if (!thresholdConfirm || !thresholdConfirm.checked) blocked = true;
        }
        commitBtn.disabled = blocked;
    }

    function refreshThresholdRow() {
        if (!thresholdRow || !sendEmails) return;
        thresholdRow.style.display = sendEmails.checked ? '' : 'none';
    }

    if (bypass) bypass.addEventListener('change', refreshCommitState);
    if (sendEmails) {
        sendEmails.addEventListener('change', function () {
            refreshThresholdRow();
            refreshCommitState();
        });
    }
    if (thresholdConfirm) thresholdConfirm.addEventListener('change', refreshCommitState);

    refreshThresholdRow();
    refreshCommitState();

    if (dryRunBtn && dryRunInput) {
        dryRunBtn.addEventListener('click', function () {
            dryRunInput.value = '1';
            // Dry run bypasses email threshold + error gating since nothing
            // actually commits. Submit directly.
            var form = document.getElementById('importCommitForm');
            if (form) form.submit();
        });
    }

    var accordion = document.getElementById('importPreviewAccordion');
    var btnExpand = document.getElementById('btnExpandAll');
    var btnCollapse = document.getElementById('btnCollapseAll');
    if (accordion && btnExpand && btnCollapse) {
        btnExpand.addEventListener('click', function () {
            accordion.querySelectorAll('details').forEach(function (d) { d.open = true; });
        });
        btnCollapse.addEventListener('click', function () {
            accordion.querySelectorAll('details').forEach(function (d) { d.open = false; });
        });
    }
});
</script>
