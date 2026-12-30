<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Service\FormRoles;
use Joomla\Component\Regforms\Administrator\Service\SetupCheck;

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
        // N51: the role the form plays (FormRoles), not its stored type
        $role = $view->roles[(int) $fd->id] ?? $fd->relationship_type;
        $c = $view->counts[(int) $fd->id] ?? [];
        $addUrl = fn (string $type, ?string $preset = null) => Route::_('index.php?option=com_regforms&task=formdefinition.add&tournament_id=' . (int) $fd->tournament_id
            . '&parent_form_id=' . (int) $fd->id . '&relationship_type=' . $type . ($preset ? '&preset=' . $preset : ''));
        $presets = FormRoles::presetsUnder($role);
        $title = $view->escape($fd->title);
?>
    <div class="rf-item-row form-def-row card mb-2" data-form-def-id="<?php echo $fd->id; ?>" data-role="<?php echo $role; ?>" style="--rf-depth: <?php echo (int) $depth; ?>">
        <div class="card-body">
            <?php if (!$view->locked) : ?><span class="drag-handle" title="<?php echo Text::_('COM_REGFORMS_TREE_DRAG'); ?>">&#x2630;</span>
            <input type="hidden" name="jform[form_order][]" value="<?php echo (int) $fd->id; ?>"><?php endif; ?>
            <span class="badge rf-chip rf-tag" title="<?php echo $view->escape(FormRoles::label($fd->relationship_type)); ?>"><?php echo $view->escape(FormRoles::label($role)); ?></span>
            <strong class="rf-item-title"><?php echo $title; ?></strong>
            <?php if ($fd->relationship_type === 'sub_form') : ?>
                <span class="badge rf-chip rf-tag"><?php echo Text::sprintf('COM_REGFORMS_TREE_UP_TO', (int) $fd->max_instances); ?></span>
            <?php endif; ?>
            <span class="rf-tree-meta"><?php echo Text::sprintf('COM_REGFORMS_TREE_COUNTS', Text::plural('COM_REGFORMS_TREE_QUESTIONS', (int) ($c['questions'] ?? 0)),
                Text::plural('COM_REGFORMS_TREE_EMAILS', (int) ($c['emails'] ?? 0))); ?></span>
            <?php $editLabel = Text::_($view->locked ? 'COM_REGFORMS_TREE_VIEW_FORM' : 'COM_REGFORMS_TREE_EDIT_FORM'); ?>
            <a href="<?php echo Route::_('index.php?option=com_regforms&task=formdefinition.edit&id=' . $fd->id); ?>"
               class="btn btn-sm rf-btn rf-icon-btn" title="<?php echo $editLabel; ?>" aria-label="<?php echo $editLabel; ?>"><span class="<?php echo $view->locked ? 'icon-eye' : 'icon-edit'; ?>" aria-hidden="true"></span></a>
            <?php if (!$view->locked) : ?>
            <div class="dropdown rf-add-menu">
                <button type="button" class="btn btn-sm rf-btn dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"
                        aria-label="<?php echo Text::sprintf('COM_REGFORMS_TREE_ADD_LABEL', $title); ?>"><span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_TREE_ADD'); ?></button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><h6 class="dropdown-header"><?php echo Text::sprintf('COM_REGFORMS_TREE_ATTACH_TO', $title); ?></h6></li>
                    <?php foreach ($presets as $key => $p) : ?>
                        <li><a class="dropdown-item" data-preset="<?php echo $key; ?>" href="<?php echo $addUrl($p['relationship_type'], $key); ?>"><?php echo Text::_($p['label']); ?><small><?php echo Text::_($p['help']); ?></small></a></li>
                    <?php endforeach; ?>
                    <?php if ($presets) : ?>
                        <li><hr class="dropdown-divider"></li>
                        <li><h6 class="dropdown-header"><?php echo Text::_('COM_REGFORMS_TREE_OTHER'); ?></h6></li>
                    <?php endif; ?>
                    <?php foreach (FormRoles::PLAIN as $type => $p) : ?>
                        <li><a class="dropdown-item" data-type="<?php echo $type; ?>" href="<?php echo $addUrl($type); ?>"><?php echo Text::_($p['label']); ?><small><?php echo Text::_($p['help']); ?></small></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn form-def-delete-btn" data-form-def-id="<?php echo (int) $fd->id; ?>"
                    title="<?php echo Text::_('COM_REGFORMS_TREE_DELETE_FORM'); ?>" aria-label="<?php echo Text::_('COM_REGFORMS_TREE_DELETE_FORM'); ?>"><span class="icon-trash" aria-hidden="true"></span></button>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!empty($fd->children)) : ?>
        <?php $renderFormTree($fd->children, $depth + 1); ?>
    <?php endif; ?>
<?php endforeach;
};

// P7: the public address under the slug, with Copy and Open (a saved tournament with a slug)
$slugHelp = Text::_('COM_REGFORMS_FIELD_SLUG_DESC');
if ($this->publicUrl !== '') {
    $url = $this->escape($this->publicUrl);
    $slugHelp .= '<span class="rf-public-url" id="publicUrl"><code>' . $url . '</code>'
        . '<button type="button" class="btn btn-sm rf-btn" data-copy="' . $url . '" aria-label="' . Text::_('COM_REGFORMS_PUBLIC_URL_COPY_LABEL') . '">'
        . '<span class="icon-copy" aria-hidden="true"></span> ' . Text::_('COM_REGFORMS_PUBLIC_URL_COPY') . '</button>'
        . '<a class="btn btn-sm rf-btn" href="' . $url . '" target="_blank" rel="noopener" aria-label="' . Text::_('COM_REGFORMS_PUBLIC_URL_OPEN_LABEL') . '">'
        . Text::_('COM_REGFORMS_PUBLIC_URL_OPEN') . '</a></span>';
}
$this->form->setFieldAttribute('slug', 'description', $slugHelp);
// P3: what each status means for families; opening asks first while the setup check lists warnings
$this->form->setFieldAttribute('status', 'description', RegformsHelper::getStatusHelpHtml()
    . ($this->setupCheckOn ? '<div class="mt-1">' . Text::_('COM_REGFORMS_STATUS_OPEN_ASKS') . '</div>' : ''));
?>

<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) $this->item->id); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">

    <?php echo $this->managerAlert; ?>

    <!-- N24: every section in the main column; Advanced settings beside it (sticky while it fits), last on a phone -->
    <div class="row">
        <div class="col-lg-8">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_SECTION_TOURNAMENT'); ?></legend>
                <?php echo $this->form->renderField('title'); ?>
                <?php echo $this->form->renderField('slug'); ?>
                <?php echo $this->form->renderField('status'); ?>
                <?php echo $this->form->renderField('notes'); ?>
            </fieldset>

            <?php if (!empty($this->item->id)) : ?>
            <fieldset class="options-form mt-4">
                <legend><?php echo Text::_('COM_REGFORMS_SECTION_FORMS'); ?></legend>

                <?php
                $addDivisionUrl = Route::_('index.php?option=com_regforms&task=formdefinition.add&tournament_id=' . $this->item->id . '&relationship_type=division');
                // N51 setup check: one list item per warning; Ignore / Stop ignoring move it between the lists (form-builder.js)
                $setupItem = function (array $w, bool $ignored) {
                    ob_start(); ?>
                    <li data-key="<?php echo $this->escape($w['key']); ?>">
                        <span class="icon-warning rf-admin-warning-text" aria-hidden="true"></span>
                        <span class="rf-setup-text"><?php echo SetupCheck::html($w); ?></span>
                        <span class="rf-setup-actions">
                            <a class="btn btn-sm rf-btn rf-setup-go" href="<?php echo Route::_('index.php?option=com_regforms&task=' . $w['action']['task']); ?>"><?php echo $this->escape($w['action']['label']); ?></a>
                            <button type="button" class="btn btn-sm rf-btn rf-setup-toggle"><?php echo Text::_($ignored ? 'COM_REGFORMS_SETUP_STOP_IGNORING' : 'COM_REGFORMS_SETUP_IGNORE'); ?></button>
                        </span>
                    </li>
                    <?php return ob_get_clean();
                };
                $shown = count($this->setupWarnings);
                $ignoredCount = count($this->setupIgnored);
                ?>
                <div id="setupCheck" class="rf-setup-check rf-panel<?php if (!$shown && !$ignoredCount) echo ' regforms-hidden'; ?>"
                     data-tournament-id="<?php echo (int) $this->item->id; ?>">
                    <h3 id="setupCheckTitle"<?php if (!$shown) echo ' class="regforms-hidden"'; ?>><span class="icon-warning rf-admin-warning-text" aria-hidden="true"></span>
                        <span><?php echo Text::sprintf('COM_REGFORMS_SETUP_TITLE', '<span id="setupCheckCount">' . Text::plural('COM_REGFORMS_SETUP_THINGS', $shown) . '</span>'); ?></span></h3>
                    <ul id="setupCheckShown" class="rf-setup-list"><?php foreach ($this->setupWarnings as $w) echo $setupItem($w, false); ?></ul>
                    <details id="setupCheckIgnored" class="rf-setup-ignored<?php if (!$ignoredCount) echo ' regforms-hidden'; ?>">
                        <summary id="setupCheckIgnoredCount"><?php echo Text::plural('COM_REGFORMS_SETUP_IGNORED', $ignoredCount); ?></summary>
                        <ul class="rf-setup-list"><?php foreach ($this->setupIgnored as $w) echo $setupItem($w, true); ?></ul>
                    </details>
                </div>
                <?php if (empty($this->formDefinitions)) : ?>
                    <div class="rf-empty-state" id="formsEmptyState">
                        <p><?php echo Text::_('COM_REGFORMS_TREE_EMPTY'); ?></p>
                        <?php if (!$this->locked) : ?>
                            <a href="<?php echo $addDivisionUrl; ?>" class="btn btn-primary"><span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_ADD_DIVISION'); ?></a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <div id="formDefinitionsList" class="form-builder-fields"
                     data-tournament-id="<?php echo (int) $this->item->id; ?>"
                     <?php echo $this->locked ? 'data-locked="1"' : ''; ?>
                     data-token="<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>">
                    <?php $renderFormTree($this->formTree, 0); ?>
                </div>
                <?php if (!$this->locked && !empty($this->formDefinitions)) : ?>
                <div class="mt-3">
                    <a href="<?php echo $addDivisionUrl; ?>" class="btn btn-sm btn-primary">
                        <span class="icon-plus" aria-hidden="true"></span>
                        <?php echo Text::_('COM_REGFORMS_ADD_DIVISION'); ?>
                    </a>
                </div>
                <?php endif; ?>
            </fieldset>
            <?php endif; ?>
        </div>
        <div class="col-lg-4">
            <div class="rf-sidebar-sticky">
                <fieldset class="options-form rf-advanced">
                    <legend><?php echo Text::_('COM_REGFORMS_ADVANCED_SETTINGS'); ?></legend>
                    <?php echo $this->form->renderField('email_from_name'); ?>
                    <?php echo $this->form->renderField('email_reply_to'); ?>
                    <?php echo $this->form->renderField('email_from'); ?>
                    <?php echo $this->form->renderField('bcc_emails'); ?>
                    <?php echo $this->form->renderField('track_history'); ?>
                    <?php echo $this->form->renderField('setup_check'); ?>
                </fieldset>
            </div>
        </div>
    </div>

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
        <h5 id="deleteFormDialogTitle"><?php echo Text::_('COM_REGFORMS_DELETE_FORM_TITLE'); ?></h5>
        <button type="button" class="btn-close" data-dialog-close aria-label="<?php echo Text::_('JCLOSE'); ?>"></button>
    </div>
    <div class="dialog-body">
        <div id="deleteFormDialogBody"></div>
        <div id="deleteFormConfirmGroup" class="mt-3 regforms-hidden">
            <label for="deleteFormConfirmInput" class="form-label"><?php echo Text::sprintf('COM_REGFORMS_DELETE_FORM_TYPE_NAME', '<strong id="deleteFormConfirmTitle"></strong>'); ?></label>
            <input type="text" id="deleteFormConfirmInput" class="form-control" autocomplete="off" spellcheck="false">
        </div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn rf-btn" data-dialog-close><?php echo Text::_('JCANCEL'); ?></button>
        <button type="button" class="btn btn-danger" id="deleteFormConfirm" disabled>
            <span class="icon-trash" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_DELETE_FORM_CONFIRM'); ?>
        </button>
    </div>
</dialog>
