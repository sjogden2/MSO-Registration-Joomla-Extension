<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;

/** @var \Joomla\Component\Regforms\Administrator\View\Tournaments\HtmlView $this */

HTMLHelper::_('behavior.multiselect');
$statusLabels = RegformsHelper::getStatusLabels();
$statusDescriptions = RegformsHelper::getStatusDescriptions();
?>

<form action="<?php echo Route::_('index.php?option=com_regforms&view=tournaments'); ?>" method="post" name="adminForm" id="adminForm">
    <div class="row">
        <div class="col-md-12">
            <div id="j-main-container" class="j-main-container">
                <?php echo RegformsHelper::hiddenSwitch('index.php?option=com_regforms&view=tournaments'); ?>
                <?php if (empty($this->items)) : ?>
                    <div class="alert alert-info">
                        <span class="icon-info-circle" aria-hidden="true"></span>
                        <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
                    </div>
                <?php else : ?>
                    <table class="table rf-rows-middle" id="tournamentList">
                        <thead>
                            <tr>
                                <td class="w-1 text-center">
                                    <?php echo HTMLHelper::_('grid.checkall'); ?>
                                </td>
                                <th scope="col">
                                    <?php echo Text::_('COM_REGFORMS_FIELD_TITLE'); ?>
                                </th>
                                <th scope="col" class="w-10 text-center">
                                    <?php echo Text::_('COM_REGFORMS_FIELD_STATUS'); ?>
                                </th>
                                <th scope="col" class="w-10 text-center">
                                    Forms
                                </th>
                                <th scope="col" class="w-10 text-center">
                                    Submissions
                                </th>
                                <th scope="col" class="w-10 text-center">
                                    <?php echo Text::_('JDATE'); ?>
                                </th>
                                <th scope="col" class="w-5 text-center">
                                    <?php echo Text::_('JGRID_HEADING_ID'); ?>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($this->items as $i => $item) : ?>
                                <tr>
                                    <td class="text-center">
                                        <?php echo HTMLHelper::_('grid.id', $i, $item->id); ?>
                                    </td>
                                    <td>
                                        <a href="<?php echo Route::_('index.php?option=com_regforms&task=tournament.edit&id=' . $item->id); ?>">
                                            <?php echo $this->escape($item->title); ?>
                                        </a>
                                        <?php $frontendUrl = $this->escape(rtrim(Uri::root(), '/') . '/registration/' . $item->slug); ?>
                                        <div class="small text-muted d-flex align-items-center gap-1">
                                            <?php $hint = RegformsHelper::managerViewHint((string) $item->status); ?>
                                            <a href="<?php echo $frontendUrl; ?>" target="_blank" rel="noopener"<?php echo $hint ? ' title="' . $this->escape($hint) . '"' : ''; ?>><?php echo $frontendUrl; ?></a>
                                            <button type="button" class="btn btn-sm rf-btn rf-icon-btn copy-url-btn"
                                                    data-url="<?php echo $frontendUrl; ?>"
                                                    title="Copy URL to clipboard" aria-label="Copy URL to clipboard">
                                                <span class="icon-copy" aria-hidden="true"></span>
                                            </button>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <span class="<?php echo RegformsHelper::getStatusBadgeClass($item->status); ?>" title="<?php echo $this->escape($statusDescriptions[$item->status] ?? ''); ?>"><?php echo $this->escape($statusLabels[$item->status] ?? $item->status); ?></span>
                                    </td>
                                    <td class="text-center">
                                        <?php echo (int) $item->form_count; ?>
                                    </td>
                                    <td class="text-center">
                                        <a href="<?php echo Route::_('index.php?option=com_regforms&view=submissions&tournament_id=' . (int) $item->id); ?>">
                                            <?php echo (int) $item->submission_count; ?>
                                        </a>
                                    </td>
                                    <td class="text-center small">
                                        <?php echo HTMLHelper::_('date', $item->created, Text::_('DATE_FORMAT_LC4')); ?>
                                    </td>
                                    <td class="text-center">
                                        <?php echo (int) $item->id; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                    <?php echo $this->pagination->getListFooter(); ?>
                <?php endif; ?>

                <input type="hidden" name="task" value="">
                <input type="hidden" name="boxchecked" value="0">
                <?php echo HTMLHelper::_('form.token'); ?>
            </div>
        </div>
    </div>
</form>

<!-- Import Tournament Definition (P44): what it creates, then the file (a form of its own: adminForm has no file upload) -->
<dialog id="importDefinitionDialog" class="regforms-admin-dialog" closedby="any" aria-labelledby="importDefinitionTitle">
    <form action="<?php echo Route::_('index.php?option=com_regforms&task=tournaments.import'); ?>" method="post" enctype="multipart/form-data" id="importForm">
        <div class="dialog-header">
            <h5 id="importDefinitionTitle"><?php echo Text::_('COM_REGFORMS_IMPORT_DEFINITION'); ?></h5>
            <button type="button" class="btn-close" data-close-dialog aria-label="<?php echo $this->escape(Text::_('JCLOSE')); ?>"></button>
        </div>
        <div class="dialog-body">
            <p id="importDefinitionHelp"><?php echo Text::_('COM_REGFORMS_IMPORT_DEFINITION_HELP'); ?></p>
            <label for="importFileInput" class="form-label"><?php echo Text::_('COM_REGFORMS_IMPORT_DEFINITION_FILE'); ?></label>
            <input type="file" name="import_file" id="importFileInput" accept=".json,application/json" class="form-control" required>
            <?php echo HTMLHelper::_('form.token'); ?>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn rf-btn" data-close-dialog><?php echo Text::_('JCANCEL'); ?></button>
            <button type="submit" class="btn btn-primary" id="importDefinitionSubmit">
                <span class="icon-upload" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_IMPORT_DEFINITION_SUBMIT'); ?>
            </button>
        </div>
    </form>
</dialog>

<script>
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.copy-url-btn').forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            var url = btn.dataset.url;
            navigator.clipboard.writeText(url).then(function() {
                var icon = btn.querySelector('[class*="icon-"]');
                if (icon) {
                    icon.className = 'icon-check';
                    setTimeout(function() { icon.className = 'icon-copy'; }, 1500);
                }
            });
        });
    });

    // The Import Tournament Definition toolbar button opens its dialog instead of submitting adminForm
    var importDialog = document.getElementById('importDefinitionDialog');
    var importBtn = document.getElementById('toolbar-upload');
    if (importBtn) {
        importBtn.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopImmediatePropagation();
            importDialog.showModal();
        }, true);
    }
    importDialog.querySelectorAll('[data-close-dialog]').forEach(function(btn) {
        btn.addEventListener('click', function() { importDialog.close(); });
    });
});
</script>
