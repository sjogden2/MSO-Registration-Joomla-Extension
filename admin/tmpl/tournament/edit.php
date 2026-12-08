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
    $badgeClasses = [
        'root' => 'bg-primary',
        'sub_form' => 'bg-success',
        'linked' => 'bg-warning text-dark',
    ];
    foreach ($nodes as $fd) :
        $badge = $badgeClasses[$fd->relationship_type] ?? 'bg-secondary';
        $label = match($fd->relationship_type) {
            'root' => 'Root',
            'sub_form' => 'Sub-form',
            'linked' => 'Linked',
            default => $fd->relationship_type,
        };
?>
    <div class="form-def-row card mb-2" data-form-def-id="<?php echo $fd->id; ?>" style="margin-left: <?php echo $depth * 2; ?>rem;">
        <div class="card-body d-flex align-items-center gap-3 flex-wrap">
            <span class="drag-handle" title="Drag to reorder">&#x2630;</span>
            <span class="badge <?php echo $badge; ?>"><?php echo $label; ?></span>
            <strong class="flex-grow-1"><?php echo $view->escape($fd->title); ?></strong>
            <?php if ($fd->max_instances > 1) : ?>
                <span class="badge bg-secondary">Max <?php echo (int) $fd->max_instances; ?></span>
            <?php endif; ?>
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . $fd->id); ?>"
               class="btn btn-sm btn-outline-primary">Edit</a>
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.add&tournament_id=' . $fd->tournament_id . '&parent_form_id=' . $fd->id . '&relationship_type=sub_form'); ?>"
               class="btn btn-sm btn-outline-success" title="Add a sub-form under this form">+ Sub-form</a>
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.add&tournament_id=' . $fd->tournament_id . '&parent_form_id=' . $fd->id . '&relationship_type=linked'); ?>"
               class="btn btn-sm btn-outline-warning" title="Add a linked form under this form">+ Linked</a>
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
                <?php echo $this->form->renderField('bcc_emails'); ?>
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
                     data-token="<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>">
                    <?php $renderFormTree($this->formTree, 0); ?>
                </div>

                <div class="mt-3">
                    <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.add&tournament_id=' . $this->item->id . '&relationship_type=root'); ?>"
                       class="btn btn-success">
                        <span class="icon-plus" aria-hidden="true"></span>
                        Add Root Form
                    </a>
                </div>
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
