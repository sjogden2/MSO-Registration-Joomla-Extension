<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\Component\Regforms\Administrator\Service\CsvImportMapping;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissionimport\HtmlView $this */

$d = $this->data;
$columns = $d['file']['columns'];
$chip = [
    CsvImportMapping::BY_CODE => ['rf-done', 'By code'],
    CsvImportMapping::CHOSEN => ['rf-done', 'Chosen'],
    CsvImportMapping::BY_LABEL => ['rf-pending', 'By label: check'],
];
$groups = [];
foreach ($d['targets'] as $t) {
    $groups[$t['group']][] = $t;
}
?>
<form action="index.php?option=com_regforms" method="post" name="adminForm" id="adminForm">
    <div class="alert alert-info">
        <strong><?php echo $this->escape($this->staged['name']); ?></strong>:
        <?php echo count($d['file']['rows']); ?> rows, <?php echo count($columns); ?> columns.
        <?php echo $this->staged['copies'] ? 'Insert as new copies: every entry in the file is added as a new entry.' : 'Entries whose UUID is already in this tournament are updated; the others are added.'; ?>
        No emails are sent.
        <?php if (!$d['file']['hasCodes']) : ?>
            <br>The file has no codes row (exported without “Include import metadata”): columns are matched by label.
        <?php endif; ?>
    </div>

    <?php if ($d['problems']) : ?>
        <div class="alert alert-danger" id="importMapProblems">
            <ul class="mb-0">
                <?php foreach ($d['problems'] as $p) : ?>
                    <li><?php echo $this->escape($p); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <fieldset class="options-form">
        <legend>Columns</legend>
        <p class="text-muted">Each column of the file and where it goes in this tournament. A column set to <em>Not imported</em> leaves those answers as they are.</p>
        <div class="table-responsive">
            <table class="table table-striped rf-rows-middle" id="importMapTable">
                <thead>
                    <tr>
                        <th scope="col" class="w-1">Column</th>
                        <th scope="col">In the file</th>
                        <th scope="col">Code</th>
                        <th scope="col">Goes to</th>
                        <th scope="col">Match</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($columns as $col) : $m = $d['mapping'][$col['index']]; ?>
                        <tr data-column="<?php echo (int) $col['index']; ?>">
                            <td><?php echo CsvImportMapping::letter($col['index']); ?></td>
                            <td><?php echo $this->escape($col['formTitle']); ?>: <strong><?php echo $this->escape($col['label']); ?></strong></td>
                            <td><?php if ($col['code'] !== null) : ?><code><?php echo $this->escape($col['code']); ?></code><?php endif; ?></td>
                            <td>
                                <select name="target[<?php echo (int) $col['index']; ?>]" class="form-select form-select-sm" aria-label="Where column <?php echo CsvImportMapping::letter($col['index']); ?> goes">
                                    <option value="">Not imported</option>
                                    <?php foreach ($groups as $group => $targets) : ?>
                                        <optgroup label="<?php echo $this->escape($group); ?>">
                                            <?php foreach ($targets as $t) : ?>
                                                <option value="<?php echo $this->escape($t['value']); ?>"<?php echo $t['value'] === $m['target'] ? ' selected' : ''; ?>><?php echo $this->escape($t['label']); ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <span class="d-block">
                                    <?php if ($m['target'] !== '' && isset($chip[$m['how']])) : ?>
                                        <span class="badge rf-chip <?php echo $chip[$m['how']][0]; ?>"><?php echo $chip[$m['how']][1]; ?></span>
                                    <?php else : ?>
                                        <span class="badge rf-chip rf-neutral">Not imported</span>
                                    <?php endif; ?>
                                    <?php if ($m['note']) : ?>
                                        <span class="small text-muted"><?php echo $this->escape($m['note']); ?></span>
                                    <?php endif; ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($d['notInFile']) : ?>
            <details class="mb-3" id="importNotInFile">
                <summary>Questions not in the file (left as they are on updated entries, empty on new ones)</summary>
                <ul>
                    <?php foreach ($d['notInFile'] as $form => $labels) : ?>
                        <li><?php echo $this->escape($form); ?>: <?php echo $this->escape(implode(', ', $labels)); ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
        <button type="submit" class="btn btn-sm btn-primary" id="importPreviewBtn" data-task="submissions.importMap">
            <span class="icon-search" aria-hidden="true"></span> Preview
        </button>
    </fieldset>

    <input type="hidden" name="task" value="">
    <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
