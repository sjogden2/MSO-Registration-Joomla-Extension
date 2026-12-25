<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissions\HtmlView $this */
$statusLabels = RegformsHelper::getStatusLabels();
$statusDescriptions = RegformsHelper::getStatusDescriptions();
?>

<div class="row">
    <div class="col-md-12">
        <div id="j-main-container" class="j-main-container">
            <?php echo RegformsHelper::hiddenSwitch('index.php?option=com_regforms&view=submissions'); ?>
            <?php if (empty($this->tournaments)) : ?>
                <div class="alert alert-info">
                    <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
                </div>
            <?php else : ?>
                <table class="table rf-rows-middle" id="tournamentSubmissionsList">
                    <thead>
                        <tr>
                            <th scope="col">Tournament</th>
                            <th scope="col" class="w-10 text-center">Status</th>
                            <th scope="col" class="w-10 text-center">Root Submissions</th>
                            <th scope="col" class="w-10 text-center">Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($this->tournaments as $item) : ?>
                            <tr>
                                <td>
                                    <a href="<?php echo Route::_('index.php?option=com_regforms&view=submissions&tournament_id=' . $item->id); ?>">
                                        <?php echo $this->escape($item->title); ?>
                                    </a>
                                </td>
                                <td class="text-center">
                                    <span class="<?php echo RegformsHelper::getStatusBadgeClass($item->status); ?>" title="<?php echo $this->escape($statusDescriptions[$item->status] ?? ''); ?>"><?php echo $this->escape($statusLabels[$item->status] ?? $item->status); ?></span>
                                </td>
                                <td class="text-center">
                                    <?php echo (int) $item->root_submission_count; ?>
                                </td>
                                <td class="text-center small">
                                    <?php echo HTMLHelper::_('date', $item->created, Text::_('DATE_FORMAT_LC4')); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</div>
