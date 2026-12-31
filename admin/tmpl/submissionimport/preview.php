<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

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
$more = function (array $list) use ($max) {
    if (count($list) > $max) {
        echo '<p class="text-muted">' . Text::sprintf('COM_REGFORMS_IMPORT_MORE', count($list) - $max) . '</p>';
    }
};
$th = fn (string ...$keys) => implode('', array_map(fn ($k) => '<th scope="col">' . Text::_('COM_REGFORMS_IMPORT_COL_' . $k) . '</th>', $keys));
?>
<form action="index.php?option=com_regforms" method="post" name="adminForm" id="adminForm">
    <div class="alert alert-info">
        <?php echo Text::sprintf('COM_REGFORMS_IMPORT_PREVIEW_OF', '<strong>' . $this->escape($this->staged['name']) . '</strong>'); ?>
        <?php echo $this->staged['copies'] ? Text::_('COM_REGFORMS_IMPORT_MODE_COPIES') : ''; ?>
        <?php echo Text::_('COM_REGFORMS_IMPORT_NO_EMAILS'); ?>
    </div>

    <?php if ($d['fileProblems']) : ?>
        <div class="alert alert-danger" id="importFileProblems">
            <p><?php echo Text::_('COM_REGFORMS_IMPORT_FILE_REFUSED'); ?></p>
            <ul class="mb-0">
                <?php foreach (array_slice($d['fileProblems'], 0, $max) as $p) : ?>
                    <li><?php echo $this->escape($p); ?></li>
                <?php endforeach; ?>
            </ul>
            <?php $more($d['fileProblems']); ?>
        </div>
    <?php else : ?>
        <fieldset class="options-form">
            <legend><?php echo Text::_('COM_REGFORMS_IMPORT_ENTRIES_LEGEND'); ?></legend>
            <table class="table table-striped rf-rows-middle w-auto" id="importCounts">
                <thead>
                    <tr><?php echo $th('FORM', 'NEW', 'CHANGED', 'UNCHANGED'); ?></tr>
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
                <p id="importRemovedByRules"><?php echo Text::plural('COM_REGFORMS_IMPORT_REMOVED_BY_RULES', (int) $r['removedByRules']); ?></p>
            <?php endif; ?>
        </fieldset>

        <?php if ($refused || $check) : ?>
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_IMPORT_PROBLEMS_LEGEND'); ?></legend>
                <?php if ($refused) : ?>
                    <div class="alert alert-danger"><?php echo Text::plural('COM_REGFORMS_IMPORT_REFUSED_N', count($refused)); ?></div>
                <?php endif; ?>
                <?php if ($check) : ?>
                    <div class="alert alert-warning"><?php echo Text::plural('COM_REGFORMS_IMPORT_CHECK_N', count($check)); ?></div>
                <?php endif; ?>
                <table class="table table-striped rf-rows-middle" id="importProblems">
                    <thead><tr><?php echo $th('ROW', 'FORM', 'ENTRY', 'KIND', 'PROBLEM'); ?></tr></thead>
                    <tbody>
                        <?php foreach (array_slice(array_merge($refused, $check), 0, $max) as $p) : ?>
                            <tr>
                                <td><?php echo (int) $p['row']; ?></td>
                                <td><?php echo $this->escape($p['form']); ?></td>
                                <td><code><?php echo $this->escape($p['uuid']); ?></code></td>
                                <td><span class="badge rf-chip <?php echo $p['bypassable'] ? 'rf-pending">' . Text::_('COM_REGFORMS_IMPORT_KIND_CHECK') : 'rf-error">' . Text::_('COM_REGFORMS_IMPORT_KIND_REFUSED'); ?></span></td>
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
                <legend><?php echo Text::_('COM_REGFORMS_IMPORT_HIDDEN_LEGEND'); ?></legend>
                <p class="text-muted"><?php echo Text::_('COM_REGFORMS_IMPORT_HIDDEN_HELP'); ?></p>
                <table class="table table-striped rf-rows-middle" id="importDropped">
                    <thead><tr><?php echo $th('ROW', 'FORM', 'ENTRY', 'QUESTION', 'ANSWER'); ?></tr></thead>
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
                <legend><?php echo Text::_('COM_REGFORMS_IMPORT_CHANGES_LEGEND'); ?></legend>
                <table class="table table-striped rf-rows-middle" id="importChanges">
                    <thead><tr><?php echo $th('ROW', 'FORM', 'ENTRY', 'QUESTION', 'WAS', 'NOW'); ?></tr></thead>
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
            <legend><?php echo Text::_('COM_REGFORMS_IMPORT_LEGEND'); ?></legend>
            <?php if ($refused) : ?>
                <p id="importBlocked"><?php echo Text::_('COM_REGFORMS_IMPORT_BLOCKED'); ?></p>
            <?php elseif (!$writes) : ?>
                <p id="importNothing"><?php echo Text::_('COM_REGFORMS_IMPORT_NOTHING'); ?></p>
            <?php else : ?>
                <?php if ($check) : ?>
                    <div class="form-check mb-2">
                        <input type="checkbox" class="form-check-input" id="importBypass" name="bypass" value="1">
                        <label class="form-check-label" for="importBypass"><?php echo Text::_('COM_REGFORMS_IMPORT_BYPASS'); ?></label>
                    </div>
                <?php endif; ?>
                <input type="hidden" name="fingerprint" value="<?php echo $this->escape($r['fingerprint']); ?>">
                <button type="submit" class="btn btn-sm btn-primary" id="importCommitBtn" data-task="submissions.importCommit"<?php echo $check ? ' data-needs="importBypass"' : ''; ?>>
                    <span class="icon-upload" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_IMPORT_COMMIT'); ?>
                </button>
            <?php endif; ?>
        </fieldset>
    <?php endif; ?>

    <input type="hidden" name="task" value="">
    <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
