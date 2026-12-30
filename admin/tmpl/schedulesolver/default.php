<?php

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;

/** @var \Joomla\Component\Regforms\Administrator\View\Schedulesolver\HtmlView $this */
$statusLabels = RegformsHelper::getStatusLabels();
?>

<div class="schedulesolver-landing">
    <p class="text-muted"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PICK_TOURNAMENT'); ?></p>

    <?php if (empty($this->tournaments)) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NO_TOURNAMENTS'); ?></div>
    <?php else : ?>
        <table class="table table-hover rf-rows-middle">
            <thead>
                <tr>
                    <th scope="col"><?php echo Text::_('COM_REGFORMS_FIELD_TITLE'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_REGFORMS_FIELD_STATUS'); ?></th>
                    <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_SCHEDULE_FORMS'); ?></th>
                    <th scope="col"><span class="visually-hidden"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_ACTIONS'); ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($this->tournaments as $t) :
                    // P38: availability-marking forms are reported, not solved
                    $solvable = (bool) array_filter($t->forms, fn ($f) => $f['solvable']);
                    $forms = function (string $class) use ($t) {
                        foreach ($t->forms as $f) : ?>
                            <span class="<?php echo $class; ?>"><?php echo $this->escape($f['title']); ?><?php if (!$f['solvable']) : ?>
                                <span class="badge rf-chip rf-neutral ms-1" title="<?php echo $this->escape(Text::_('COM_REGFORMS_SCHEDULESOLVER_AVAILABILITY_TITLE')); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_AVAILABILITY'); ?></span><?php endif; ?></span>
                        <?php endforeach;
                    }; ?>
                    <tr data-tournament="<?php echo (int) $t->id; ?>">
                        <td>
                            <?php echo $this->escape($t->title); ?>
                            <?php // On a phone the forms go under the title (their column is hidden) ?>
                            <span class="d-block d-md-none small text-muted"><?php $forms('d-block'); ?></span>
                        </td>
                        <td><span class="<?php echo RegformsHelper::getStatusBadgeClass($t->status); ?>"><?php echo $this->escape($statusLabels[$t->status] ?? $t->status); ?></span></td>
                        <td class="d-none d-md-table-cell"><?php $forms('d-block'); ?></td>
                        <td>
                            <div class="schedulesolver-row-actions">
                            <?php if ($solvable) : ?>
                                <a class="btn btn-sm rf-btn" href="<?php echo Route::_('index.php?option=com_regforms&view=schedulesolver&id=' . (int) $t->id); ?>"
                                   aria-label="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_SCHEDULESOLVER_OPEN_OF', $t->title)); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_OPEN'); ?></a>
                            <?php else : ?>
                                <span class="small text-muted"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NOTHING_TO_SOLVE'); ?></span>
                            <?php endif; ?>
                            <a class="btn btn-sm rf-btn" href="<?php echo Route::_('index.php?option=com_regforms&view=schedulereport&id=' . (int) $t->id); ?>"
                               aria-label="<?php echo $this->escape(Text::sprintf('COM_REGFORMS_SCHEDULEREPORT_OF', $t->title)); ?>"><?php echo Text::_('COM_REGFORMS_SCHEDULEREPORT'); ?></a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
