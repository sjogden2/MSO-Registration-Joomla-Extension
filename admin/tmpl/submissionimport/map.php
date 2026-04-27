<?php

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissionimport\HtmlView $this */

$stash = $this->stash;
$columns = $stash['parsed']['columns'] ?? [];
$mapping = $stash['mapping'] ?? [];
$autoMapping = $stash['autoMapping'] ?? $mapping;
$unknownFormCodes = $stash['unknownFormCodes'] ?? [];
$catalog = $this->targetCatalog;
$filename = $stash['filename'] ?? '';
$options = $stash['options'] ?? [];
$hasTokens = (bool) ($stash['parsed']['hasTokens'] ?? false);

$autoTargetByIdx = [];
foreach ($autoMapping as $idx => $m) {
    $autoTargetByIdx[(int) $idx] = $m['action'] === 'map' ? (string) $m['target'] : 'ignore';
}
?>

<div class="row submissions-import-map">
    <div class="col-md-12">
        <div id="j-main-container" class="j-main-container">

            <div class="alert alert-info">
                <strong>File:</strong> <?php echo $this->escape($filename); ?><br>
                <strong>Tournament:</strong> <?php echo $this->escape($this->tournament->title); ?><br>
                <strong>Token row detected:</strong> <?php echo $hasTokens ? 'yes' : 'no — using fuzzy label match'; ?>
            </div>

            <?php if (!empty($unknownFormCodes)) : ?>
                <div class="alert alert-warning">
                    <strong>Form codes not in this tournament:</strong>
                    <code><?php echo $this->escape(implode(', ', $unknownFormCodes)); ?></code>.
                    Affected columns are set to <em>Ignore</em> by default. Remap below to import those values.
                </div>
            <?php endif; ?>

            <form method="post" action="index.php" id="importMapForm">
                <input type="hidden" name="option" value="com_regforms">
                <input type="hidden" name="task" value="submissions.importMap">
                <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
                <input type="hidden" name="force_insert_as_new" value="<?php echo !empty($options['forceInsertAsNew']) ? 1 : 0; ?>">
                <input type="hidden" name="send_emails" value="<?php echo !empty($options['sendEmails']) ? 1 : 0; ?>">
                <input type="hidden" name="<?php echo Session::getFormToken(); ?>" value="1">

                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <strong>Column mapping</strong>
                        <div class="d-flex gap-2 align-items-center">
                            <input type="text" id="mapFilter" class="form-control form-control-sm" placeholder="Filter columns…" style="width: 220px;">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="btnIgnoreUnmapped" title="Set every currently-Ignored column's status badge to confirmed">
                                Ignore all unmapped
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="btnResetAuto" title="Reset every dropdown to the auto-mapper's choice">
                                Reset to auto-map
                            </button>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <table class="table table-sm table-hover mb-0" id="mapTable">
                            <thead>
                                <tr>
                                    <th style="width: 28%;">CSV column</th>
                                    <th style="width: 22%;">Token</th>
                                    <th style="width: 12%;">Detected</th>
                                    <th style="width: 30%;">Target</th>
                                    <th style="width: 8%;">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($columns as $col) :
                                    $idx = (int) $col['index'];
                                    $m = $mapping[$idx] ?? ['action' => 'ignore', 'target' => null, 'kind' => null, 'source' => null];
                                    $current = $m['action'] === 'map' ? (string) $m['target'] : 'ignore';
                                    $autoTarget = $autoTargetByIdx[$idx] ?? 'ignore';
                                    $kind = $col['kind'] ?? 'unknown';
                                    $source = $m['source'] ?? null;

                                    $statusBadge = 'bg-secondary';
                                    $statusText = 'Ignored';
                                    if ($m['action'] === 'map') {
                                        if ($source === 'token') {
                                            $statusBadge = 'bg-success';
                                            $statusText = 'Auto (token)';
                                        } elseif ($source === 'fuzzy') {
                                            $statusBadge = 'bg-info text-dark';
                                            $statusText = 'Auto (label)';
                                        } elseif ($source === 'manual') {
                                            $statusBadge = 'bg-primary';
                                            $statusText = 'Manual';
                                        } else {
                                            $statusBadge = 'bg-success';
                                            $statusText = 'Mapped';
                                        }
                                    } elseif ($kind !== 'unknown' && $kind !== null) {
                                        $statusBadge = 'bg-warning text-dark';
                                        $statusText = 'Needs attention';
                                    }

                                    $filterText = strtolower(trim(
                                        ($col['fieldLabel'] ?? '') . ' '
                                        . ($col['formTitle'] ?? '') . ' '
                                        . ($col['token'] ?? '')
                                    ));
                                ?>
                                    <tr data-col-idx="<?php echo $idx; ?>"
                                        data-auto-target="<?php echo $this->escape($autoTarget); ?>"
                                        data-filter="<?php echo $this->escape($filterText); ?>">
                                        <td>
                                            <div><strong><?php echo $this->escape($col['fieldLabel'] ?? '(no label)'); ?></strong></div>
                                            <div class="text-muted small"><?php echo $this->escape($col['formTitle'] ?? ''); ?></div>
                                        </td>
                                        <td>
                                            <?php if (!empty($col['token'])) : ?>
                                                <code class="small"><?php echo $this->escape($col['token']); ?></code>
                                            <?php else : ?>
                                                <span class="text-muted small">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="small">
                                            <?php
                                            $kindLabel = match ($kind) {
                                                'uuid' => 'UUID',
                                                'parent_uuid' => 'Parent UUID',
                                                'created' => 'Created',
                                                'modified' => 'Modified',
                                                'field' => 'Field',
                                                default => 'Unknown',
                                            };
                                            echo $this->escape($kindLabel);
                                            ?>
                                        </td>
                                        <td>
                                            <select name="mapping[<?php echo $idx; ?>]"
                                                    class="form-select form-select-sm map-target-select">
                                                <option value="ignore" <?php echo $current === 'ignore' ? 'selected' : ''; ?>>— Ignore —</option>
                                                <?php foreach ($catalog as $form) : ?>
                                                    <optgroup label="<?php echo $this->escape($form['title']); ?>">
                                                        <?php
                                                        $uuidVal = 'uuid:' . $form['id'];
                                                        ?>
                                                        <option value="<?php echo $this->escape($uuidVal); ?>" <?php echo $current === $uuidVal ? 'selected' : ''; ?>>
                                                            UUID
                                                        </option>
                                                        <?php if (!$form['isRoot']) :
                                                            $puVal = 'parent_uuid:' . $form['id'];
                                                        ?>
                                                            <option value="<?php echo $this->escape($puVal); ?>" <?php echo $current === $puVal ? 'selected' : ''; ?>>
                                                                Parent UUID
                                                            </option>
                                                        <?php endif; ?>
                                                        <?php
                                                        $createdVal = 'created:' . $form['id'];
                                                        $modifiedVal = 'modified:' . $form['id'];
                                                        ?>
                                                        <option value="<?php echo $this->escape($createdVal); ?>" <?php echo $current === $createdVal ? 'selected' : ''; ?>>
                                                            Created
                                                        </option>
                                                        <option value="<?php echo $this->escape($modifiedVal); ?>" <?php echo $current === $modifiedVal ? 'selected' : ''; ?>>
                                                            Modified
                                                        </option>
                                                        <?php foreach ($form['fields'] as $field) :
                                                            $fVal = 'field:' . $form['id'] . ':' . $field['id'];
                                                        ?>
                                                            <option value="<?php echo $this->escape($fVal); ?>" <?php echo $current === $fVal ? 'selected' : ''; ?>>
                                                                <?php echo $this->escape($field['label']); ?><?php echo $field['required'] ? ' *' : ''; ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </optgroup>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td>
                                            <span class="badge map-status <?php echo $statusBadge; ?>"><?php echo $this->escape($statusText); ?></span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="d-flex flex-column gap-1 mb-3">
                    <div class="form-check">
                        <input type="checkbox" id="mapForceInsert" class="form-check-input"
                               <?php echo !empty($options['forceInsertAsNew']) ? 'checked' : ''; ?>>
                        <label for="mapForceInsert" class="form-check-label">
                            Force insert as new (replace UUIDs before commit)
                        </label>
                    </div>
                    <div class="form-check">
                        <input type="checkbox" id="mapSendEmails" class="form-check-input"
                               <?php echo !empty($options['sendEmails']) ? 'checked' : ''; ?>>
                        <label for="mapSendEmails" class="form-check-label">
                            Send emails after import (also configurable on the preview page)
                        </label>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary">
                    Continue to preview
                </button>
            </form>

            <form method="post" action="index.php" id="importResetAutoForm" class="d-inline ms-1">
                <input type="hidden" name="option" value="com_regforms">
                <input type="hidden" name="task" value="submissions.importMap">
                <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
                <input type="hidden" name="reset_auto" value="1">
                <input type="hidden" name="force_insert_as_new" id="resetAutoForceInsert" value="<?php echo !empty($options['forceInsertAsNew']) ? 1 : 0; ?>">
                <input type="hidden" name="<?php echo Session::getFormToken(); ?>" value="1">
                <button type="submit" class="btn btn-outline-secondary" id="btnResetAutoServer">
                    Re-run auto-map (server)
                </button>
            </form>

            <form method="post" action="index.php" class="d-inline ms-1">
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
    (function () {
        var force = document.getElementById('mapForceInsert');
        var hidden = document.querySelector('#importMapForm input[name="force_insert_as_new"]');
        var resetHidden = document.getElementById('resetAutoForceInsert');
        if (force && hidden) {
            force.addEventListener('change', function () {
                hidden.value = force.checked ? 1 : 0;
                if (resetHidden) resetHidden.value = force.checked ? 1 : 0;
            });
        }

        var emails = document.getElementById('mapSendEmails');
        var emailsHidden = document.querySelector('#importMapForm input[name="send_emails"]');
        if (emails && emailsHidden) {
            emails.addEventListener('change', function () {
                emailsHidden.value = emails.checked ? 1 : 0;
            });
        }
    })();
</script>
