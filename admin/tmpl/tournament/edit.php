<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;

/** @var \Joomla\Component\Regforms\Administrator\View\Tournament\HtmlView $this */

HTMLHelper::_('behavior.formvalidator');
HTMLHelper::_('behavior.keepalive');

/** @var Joomla\CMS\WebAsset\WebAssetManager $wa */
$wa = Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->useScript('com_regforms.form-builder-script');
$wa->useStyle('com_regforms.form-builder-styles');

$view = $this;
$renderFormTree = null;
$renderFormTree = function (array $nodes, int $depth) use ($view, &$renderFormTree) {
    foreach ($nodes as $fd) :
        $label = match($fd->relationship_type) {
            'division' => 'Division',
            'sub_form' => 'Sub-form',
            'linked' => 'Linked',
            default => $fd->relationship_type,
        };
?>
    <div class="rf-item-row form-def-row card mb-2" data-form-def-id="<?php echo $fd->id; ?>" style="--rf-depth: <?php echo (int) $depth; ?>">
        <div class="card-body">
            <?php if (!$view->locked) : ?><span class="drag-handle" title="Drag to reorder">&#x2630;</span>
            <input type="hidden" name="jform[form_order][]" value="<?php echo (int) $fd->id; ?>"><?php endif; ?>
            <span class="badge rf-chip rf-tag"><?php echo $label; ?></span>
            <strong class="rf-item-title"><?php echo $view->escape($fd->title); ?></strong>
            <?php if ($fd->max_instances > 1) : ?>
                <span class="badge rf-chip rf-tag">Max <?php echo (int) $fd->max_instances; ?></span>
            <?php endif; ?>
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . $fd->id); ?>"
               class="btn btn-sm rf-btn rf-icon-btn" <?php echo $view->locked
                ? 'title="View form" aria-label="View form"><span class="icon-eye" aria-hidden="true"></span>'
                : 'title="Edit form" aria-label="Edit form"><span class="icon-edit" aria-hidden="true"></span>'; ?></a>
            <?php if (!$view->locked) : ?>
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.add&tournament_id=' . $fd->tournament_id . '&parent_form_id=' . $fd->id . '&relationship_type=sub_form'); ?>"
               class="btn btn-sm rf-btn" title="Add a sub-form under this form"><span class="icon-plus" aria-hidden="true"></span> Add Sub-form</a>
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.add&tournament_id=' . $fd->tournament_id . '&parent_form_id=' . $fd->id . '&relationship_type=linked'); ?>"
               class="btn btn-sm rf-btn" title="Add a linked form under this form"><span class="icon-plus" aria-hidden="true"></span> Add Linked Form</a>
            <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn form-def-delete-btn" data-form-def-id="<?php echo (int) $fd->id; ?>"
                    title="Delete form" aria-label="Delete form"><span class="icon-trash" aria-hidden="true"></span></button>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!empty($fd->children)) : ?>
        <?php $renderFormTree($fd->children, $depth + 1); ?>
    <?php endif; ?>
<?php endforeach;
};
?>

<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) $this->item->id); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">

    <div class="row">
        <div class="col-lg-8">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_TOURNAMENT_DETAILS'); ?></legend>
                <?php echo $this->form->renderField('title'); ?>
                <?php echo $this->form->renderField('slug'); ?>
                <?php echo $this->form->renderField('description'); ?>
                <?php $this->form->setFieldAttribute('status', 'description', RegformsHelper::getStatusHelpHtml()); ?>
                <?php echo $this->form->renderField('status'); ?>
            </fieldset>
        </div>
        <div class="col-lg-4">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_SETTINGS'); ?></legend>
                <?php echo $this->form->renderField('email_from_name'); ?>
                <?php echo $this->form->renderField('email_reply_to'); ?>
                <?php echo $this->form->renderField('email_from'); ?>
                <?php echo $this->form->renderField('bcc_emails'); ?>
                <?php echo $this->form->renderField('track_history'); ?>
            </fieldset>
        </div>
    </div>

    <?php if (!empty($this->item->id)) : ?>
    <div class="row mt-4">
        <div class="col-12">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_FORM_DEFINITIONS'); ?></legend>

                <?php if (empty($this->formDefinitions)) : ?>
                    <div class="alert alert-info">
                        No form definitions yet. Save the tournament first, then add forms.
                    </div>
                <?php endif; ?>

                <div id="formDefinitionsList" class="form-builder-fields"
                     data-tournament-id="<?php echo (int) $this->item->id; ?>"
                     <?php echo $this->locked ? 'data-locked="1"' : ''; ?>
                     data-token="<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>">
                    <?php $renderFormTree($this->formTree, 0); ?>
                </div>

                <?php if (!$this->locked) : ?>
                <div class="mt-3">
                    <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.add&tournament_id=' . $this->item->id . '&relationship_type=division'); ?>"
                       class="btn btn-sm btn-primary">
                        <span class="icon-plus" aria-hidden="true"></span>
                        Add Division
                    </a>
                </div>
                <?php endif; ?>
            </fieldset>
        </div>
    </div>
    <?php endif; ?>

    <?php echo $this->form->renderField('id'); ?>
    <?php echo $this->form->renderField('created'); ?>
    <?php echo $this->form->renderField('modified'); ?>
    <?php echo $this->form->renderField('created_by'); ?>
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>

<!-- Delete form: filled by form-builder.js from formdefinitions.deleteFormPreview -->
<dialog id="deleteFormDialog" class="regforms-admin-dialog" closedby="any" aria-labelledby="deleteFormDialogTitle">
    <div class="dialog-header">
        <h5 id="deleteFormDialogTitle">Delete form</h5>
        <button type="button" class="btn-close" data-dialog-close aria-label="Close"></button>
    </div>
    <div class="dialog-body">
        <div id="deleteFormDialogBody"></div>
        <div id="deleteFormConfirmGroup" class="mt-3 regforms-hidden">
            <label for="deleteFormConfirmInput" class="form-label">Type the form's name, <strong id="deleteFormConfirmTitle"></strong>, to confirm:</label>
            <input type="text" id="deleteFormConfirmInput" class="form-control" autocomplete="off" spellcheck="false">
        </div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" data-dialog-close>Cancel</button>
        <button type="button" class="btn btn-danger" id="deleteFormConfirm" disabled>
            <span class="icon-trash" aria-hidden="true"></span> Delete permanently
        </button>
    </div>
</dialog>
