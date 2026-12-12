<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissionimport\HtmlView $this */

$d = $this->data;
$r = $d['result'];
$max = 300;    // rows shown per list; the counts are complete
$forms = array_column($d['catalog'], 'title', 'id');
$refused = $r ? array_values(array_filter($r['problems'], fn ($p) => !$p['bypassable'])) : [];
$check = $r ? array_values(array_filter($r['problems'], fn ($p) => $p['bypassable'])) : [];
$writes = 0;
foreach ($r['counts'] ?? [] as $c) {
    $writes += ($c['create'] ?? 0) + ($c['update'] ?? 0);
}
$n = fn (int $count, string $one, string $many) => $count . ' ' . ($count === 1 ? $one : $many);
$more = function (array $list) use ($max) {
    if (count($list) > $max) {
        echo '<p class="text-muted">… and ' . (count($list) - $max) . ' more.</p>';
    }
};
?>
<form action="index.php?option=com_regforms" method="post" name="adminForm" id="adminForm">
    <div class="alert alert-info">
        Preview of <strong><?php echo $this->escape($this->staged['name']); ?></strong>: nothing is stored until you click Import.
        <?php echo $this->staged['copies'] ? 'Insert as new copies: every entry in the file is added as a new entry.' : ''; ?>
        No emails are sent.
    </div>

    <?php if ($d['fileProblems']) : ?>
        <div class="alert alert-danger" id="importFileProblems">
            <p>The file cannot be imported:</p>
            <ul class="mb-0">
                <?php foreach (array_slice($d['fileProblems'], 0, $max) as $p) : ?>
                    <li><?php echo $this->escape($p); ?></li>
                <?php endforeach; ?>
            </ul>
            <?php $more($d['fileProblems']); ?>
        </div>
    <?php else : ?>
        <fieldset class="options-form">
            <legend>Entries</legend>
            <table class="table table-striped rf-rows-middle w-auto" id="importCounts">
                <thead>
                    <tr><th scope="col">Form</th><th scope="col">New</th><th scope="col">Changed</th><th scope="col">Unchanged</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($r['counts'] as $formId => $c) : ?>
                        <tr data-form="<?php echo (int) $formId; ?>">
                            <td><?php echo $this->escape($forms[$formId]); ?></td>
                            <td><?php echo (int) ($c['create'] ?? 0); ?></td>
                            <td><?php echo (int) ($c['update'] ?? 0); ?></td>
                            <td><?php echo (int) ($c['unchanged'] ?? 0); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($r['removedByRules']) : ?>
                <p id="importRemovedByRules"><?php echo $n((int) $r['removedByRules'], 'stored answer is', 'stored answers are'); ?> removed because a show rule now hides their question (as a family's edit would).</p>
            <?php endif; ?>
        </fieldset>

        <?php if ($refused || $check) : ?>
            <fieldset class="options-form">
                <legend>Problems</legend>
                <?php if ($refused) : ?>
                    <div class="alert alert-danger"><?php echo $n(count($refused), 'entry cannot', 'entries cannot'); ?> be imported. Fix the file (or this tournament) and upload it again.</div>
                <?php endif; ?>
                <?php if ($check) : ?>
                    <div class="alert alert-warning"><?php echo $n(count($check), 'value does not', 'values do not'); ?> pass the checks (marked Check). With “Import anyway” they are imported as they are.</div>
                <?php endif; ?>
                <table class="table table-striped rf-rows-middle" id="importProblems">
                    <thead><tr><th scope="col">Row</th><th scope="col">Form</th><th scope="col">Entry</th><th scope="col">Kind</th><th scope="col">Problem</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice(array_merge($refused, $check), 0, $max) as $p) : ?>
                            <tr>
                                <td><?php echo (int) $p['row']; ?></td>
                                <td><?php echo $this->escape($p['form']); ?></td>
                                <td><code><?php echo $this->escape($p['uuid']); ?></code></td>
                                <td><span class="badge rf-chip <?php echo $p['bypassable'] ? 'rf-pending">Check' : 'rf-error">Refused'; ?></span></td>
                                <td><?php echo $this->escape($p['message']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $more(array_merge($refused, $check)); ?>
            </fieldset>
        <?php endif; ?>

        <?php if ($r['dropped']) : ?>
            <fieldset class="options-form">
                <legend>Answers to hidden questions</legend>
                <p class="text-muted">A show rule hides these questions for the entry, so their answers in the file are not imported (as on the public form).</p>
                <table class="table table-striped rf-rows-middle" id="importDropped">
                    <thead><tr><th scope="col">Row</th><th scope="col">Form</th><th scope="col">Entry</th><th scope="col">Question</th><th scope="col">Answer in the file</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($r['dropped'], 0, $max) as $x) : ?>
                            <tr>
                                <td><?php echo (int) $x['row']; ?></td>
                                <td><?php echo $this->escape($x['form']); ?></td>
                                <td><code><?php echo $this->escape($x['uuid']); ?></code></td>
                                <td><?php echo $this->escape($x['question']); ?></td>
                                <td><?php echo $this->escape($x['value']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $more($r['dropped']); ?>
            </fieldset>
        <?php endif; ?>

        <?php if ($r['changes']) : ?>
            <fieldset class="options-form">
                <legend>Changed answers</legend>
                <table class="table table-striped rf-rows-middle" id="importChanges">
                    <thead><tr><th scope="col">Row</th><th scope="col">Form</th><th scope="col">Entry</th><th scope="col">Question</th><th scope="col">Was</th><th scope="col">Now</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($r['changes'], 0, $max) as $x) : ?>
                            <tr>
                                <td><?php echo (int) $x['row']; ?></td>
                                <td><?php echo $this->escape($x['form']); ?></td>
                                <td><code><?php echo $this->escape($x['uuid']); ?></code></td>
                                <td><?php echo $this->escape($x['question']); ?></td>
                                <td><?php echo $this->escape($x['old']); ?></td>
                                <td><?php echo $this->escape($x['new']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $more($r['changes']); ?>
            </fieldset>
        <?php endif; ?>

        <fieldset class="options-form">
            <legend>Import</legend>
            <?php if ($refused) : ?>
                <p id="importBlocked">Nothing can be imported while entries are refused (all or nothing).</p>
            <?php elseif (!$writes) : ?>
                <p id="importNothing">Nothing to import: every entry in the file is already stored as it is.</p>
            <?php else : ?>
                <?php if ($check) : ?>
                    <div class="form-check mb-2">
                        <input type="checkbox" class="form-check-input" id="importBypass" name="bypass" value="1">
                        <label class="form-check-label" for="importBypass">Import anyway: store the values marked Check as they are</label>
                    </div>
                <?php endif; ?>
                <input type="hidden" name="fingerprint" value="<?php echo $this->escape($r['fingerprint']); ?>">
                <button type="submit" class="btn btn-sm btn-primary" id="importCommitBtn" data-task="submissions.importCommit"<?php echo $check ? ' data-needs="importBypass"' : ''; ?>>
                    <span class="icon-upload" aria-hidden="true"></span> Import
                </button>
            <?php endif; ?>
        </fieldset>
    <?php endif; ?>

    <input type="hidden" name="task" value="">
    <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
