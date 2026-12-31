<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Joomla\Component\Regforms\Administrator\View\Submission\HtmlView $this */

$item = $this->item;
?>

<?php if (!$item) : ?>
    <div class="alert alert-danger"><?php echo Text::_('COM_REGFORMS_GONE_ENTRY'); ?></div>
<?php else : ?>
<div class="row">
    <div class="col-lg-8">
        <div class="card mb-3">
            <div class="card-header">
                <h4>Submission: <code><?php echo $this->escape($item->uuid); ?></code></h4>
            </div>
            <div class="card-body">
                <dl class="row">
                    <dt class="col-sm-3">Status</dt>
                    <dd class="col-sm-9"><span class="badge rf-chip <?php echo $item->status === 'draft' ? 'rf-pending' : 'rf-done'; ?>"><?php echo $this->escape(ucfirst($item->status)); ?></span></dd>
                    <dt class="col-sm-3">Created</dt>
                    <dd class="col-sm-9"><?php echo HTMLHelper::_('date', $item->created, Text::_('DATE_FORMAT_LC2')); ?></dd>
                    <dt class="col-sm-3">Modified</dt>
                    <dd class="col-sm-9"><?php echo HTMLHelper::_('date', $item->modified, Text::_('DATE_FORMAT_LC2')); ?></dd>
                    <dt class="col-sm-3">Submitted By</dt>
                    <dd class="col-sm-9"><?php echo $this->escape($item->submitted_by_email ?: '-'); ?></dd>
                </dl>

                <h5 class="mt-4">Field Values</h5>
                <table class="table table-striped">
                    <thead>
                        <tr>
                            <th>Field</th>
                            <th>Type</th>
                            <th>Value</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($item->values as $val) : ?>
                            <tr>
                                <td><strong><?php echo $this->escape($val->label); ?></strong></td>
                                <td><span class="badge rf-chip rf-tag"><?php echo $this->escape($val->field_type); ?></span></td>
                                <td><?php echo $this->escape($val->value); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <?php if (!empty($item->children)) : ?>
        <div class="card">
            <div class="card-header">
                <h5>Attached Entries (<?php echo count($item->children); ?>)</h5>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($item->children as $child) : ?>
                    <a href="<?php echo Route::_('index.php?option=com_regforms&view=submission&id=' . (int) $child->id); ?>"
                       class="list-group-item list-group-item-action">
                        <div class="d-flex justify-content-between">
                            <span class="badge rf-chip rf-tag"><?php echo $this->escape($child->form_title ?? $child->relationship_type); ?></span>
                            <code><?php echo $this->escape(substr($child->uuid, 0, 8)); ?>...</code>
                        </div>
                        <small class="text-muted"><?php echo $this->escape($child->form_title); ?></small>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
