<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Administrator\Service\CsvImportMapping;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissionimport\HtmlView $this */

$d = $this->data;
$columns = $d['file']['columns'];
$chip = [
    CsvImportMapping::BY_CODE => ['rf-done', Text::_('COM_REGFORMS_IMPORT_MATCH_BY_CODE')],
    CsvImportMapping::CHOSEN => ['rf-done', Text::_('COM_REGFORMS_IMPORT_MATCH_CHOSEN')],
    CsvImportMapping::BY_LABEL => ['rf-pending', Text::_('COM_REGFORMS_IMPORT_MATCH_BY_LABEL')],
];
$groups = [];
foreach ($d['targets'] as $t) {
    $groups[$t['group']][] = $t;
}
?>
<form action="index.php?option=com_regforms" method="post" name="adminForm" id="adminForm">
    <div class="alert alert-info">
        <?php echo Text::sprintf('COM_REGFORMS_IMPORT_FILE_SIZE', '<strong>' . $this->escape($this->staged['name']) . '</strong>',
            Text::plural('COM_REGFORMS_IMPORT_N_ROWS', count($d['file']['rows'])), Text::plural('COM_REGFORMS_IMPORT_N_COLUMNS', count($columns))); ?>
        <?php echo Text::_($this->staged['copies'] ? 'COM_REGFORMS_IMPORT_MODE_COPIES' : 'COM_REGFORMS_IMPORT_MODE_UPDATE'); ?>
        <?php echo Text::_('COM_REGFORMS_IMPORT_NO_EMAILS'); ?>
        <?php if (!$d['file']['hasCodes']) : ?>
            <br><?php echo Text::_('COM_REGFORMS_IMPORT_NO_CODES'); ?>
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
        <legend><?php echo Text::_('COM_REGFORMS_IMPORT_COLUMNS_LEGEND'); ?></legend>
        <p class="text-muted"><?php echo Text::_('COM_REGFORMS_IMPORT_COLUMNS_HELP'); ?></p>
        <div class="table-responsive">
            <table class="table table-striped rf-rows-middle" id="importMapTable">
                <thead>
                    <tr>
                        <th scope="col" class="w-1"><?php echo Text::_('COM_REGFORMS_IMPORT_COL_COLUMN'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_IMPORT_COL_IN_FILE'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_IMPORT_COL_CODE'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_IMPORT_COL_GOES_TO'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_REGFORMS_IMPORT_COL_MATCH'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($columns as $col) : $m = $d['mapping'][$col['index']]; ?>
                        <tr data-column="<?php echo (int) $col['index']; ?>">
                            <td><?php echo CsvImportMapping::letter($col['index']); ?></td>
                            <td><?php echo $this->escape($col['formTitle']); ?>: <strong><?php echo $this->escape($col['label']); ?></strong></td>
                            <td><?php if ($col['code'] !== null) : ?><code><?php echo $this->escape($col['code']); ?></code><?php endif; ?></td>
                            <td>
                                <select name="target[<?php echo (int) $col['index']; ?>]" class="form-select form-select-sm" aria-label="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_IMPORT_GOES_TO_ARIA', CsvImportMapping::letter($col['index']))); ?>">
                                    <option value=""><?php echo Text::_('COM_REGFORMS_IMPORT_NOT_IMPORTED'); ?></option>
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
                                        <span class="badge rf-chip rf-neutral"><?php echo Text::_('COM_REGFORMS_IMPORT_NOT_IMPORTED'); ?></span>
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
                <summary><?php echo Text::_('COM_REGFORMS_IMPORT_NOT_IN_FILE'); ?></summary>
                <ul>
                    <?php foreach ($d['notInFile'] as $form => $labels) : ?>
                        <li><?php echo $this->escape($form); ?>: <?php echo $this->escape(implode(', ', $labels)); ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
        <button type="submit" class="btn btn-sm btn-primary" id="importPreviewBtn" data-task="submissions.importMap">
            <span class="icon-search" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_IMPORT_PREVIEW'); ?>
        </button>
    </fieldset>

    <input type="hidden" name="task" value="">
    <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
