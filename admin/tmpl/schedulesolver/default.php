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
                    <th scope="col"><span class="visually-hidden"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_OPEN'); ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($this->tournaments as $t) : ?>
                    <tr>
                        <td><?php echo $this->escape($t->title); ?></td>
                        <td><span class="<?php echo RegformsHelper::getStatusBadgeClass($t->status); ?>"><?php echo $this->escape($statusLabels[$t->status] ?? $t->status); ?></span></td>
                        <td>
                            <a class="btn btn-sm rf-btn"
                               href="<?php echo Route::_('index.php?option=com_regforms&view=schedulesolver&id=' . (int) $t->id); ?>">
                                <?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_OPEN'); ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
