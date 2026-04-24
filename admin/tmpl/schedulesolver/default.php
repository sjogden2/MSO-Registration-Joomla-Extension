<?php

defined('_JEXEC') or die;

use Joomla\CMS\Router\Route;
use Joomla\CMS\Language\Text;

/** @var \Joomla\Component\Regforms\Administrator\View\Schedulesolver\HtmlView $this */
?>

<div class="schedulesolver-landing">
    <p class="text-muted"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_PICK_TOURNAMENT'); ?></p>

    <?php if (empty($this->tournaments)) : ?>
        <div class="alert alert-info"><?php echo Text::_('COM_REGFORMS_SCHEDULESOLVER_NO_TOURNAMENTS'); ?></div>
    <?php else : ?>
        <table class="table table-hover">
            <thead>
                <tr>
                    <th><?php echo Text::_('COM_REGFORMS_FIELD_TITLE'); ?></th>
                    <th><?php echo Text::_('COM_REGFORMS_FIELD_STATUS'); ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($this->tournaments as $t) : ?>
                    <tr>
                        <td><?php echo $this->escape($t->title); ?></td>
                        <td><span class="badge bg-secondary"><?php echo $this->escape($t->status); ?></span></td>
                        <td>
                            <a class="btn btn-sm btn-primary"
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
