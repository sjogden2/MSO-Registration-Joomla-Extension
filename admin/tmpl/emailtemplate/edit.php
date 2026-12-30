<?php

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Joomla\Component\Regforms\Administrator\View\EmailTemplate\HtmlView $this */

HTMLHelper::_('behavior.formvalidator');
HTMLHelper::_('behavior.keepalive');

$placeholders = $this->placeholders;
$emailFields = $this->emailFields ?? [];

// A placeholder button: inserts (and its copy button copies) $placeholder; the label is short (the section
// legend names the form), the tooltip starts with the exact placeholder. With $description shown, the line
// under it says what the placeholder gives (P32) and $example how it is used.
$button = function (string $placeholder, string $label, string $description, bool $shownLine = false, string $example = ''): void {
    $shown = str_starts_with($placeholder, '[[#each:') ? strtok($placeholder, "\n") . ' … [[/each]]' : $placeholder;
    if ($shownLine) {
        echo '<div class="rf-ph-item">';
    }
    ?>
    <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
            data-placeholder="<?php echo htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8'); ?>"
            title="<?php echo htmlspecialchars($shown . ' — ' . $description, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></button>
    <?php
    if ($shownLine) {
        echo '<p class="small text-muted rf-ph-desc">' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8');
        if ($example !== '') {
            echo ' ' . Text::sprintf('COM_REGFORMS_EMAIL_PH_EXAMPLE', '<code class="rf-ph-example">' . htmlspecialchars($example, ENT_QUOTES, 'UTF-8') . '</code>');
        }
        echo '</p></div>';
    }
};
$keysOf = [\Joomla\Component\Regforms\Administrator\View\Emailtemplate\HtmlView::class, 'keysOf'];
$heading = fn (string $key) => '<h3 class="rf-advanced-heading">' . Text::_($key) . '</h3>';

// Stored recipient rows (JSON) for the scripts: the template's and its failure notice's
$stored = function (string $column): string {
    $value = $this->form->getValue($column) ?? ($this->item->$column ?? '');
    return is_string($value) ? $value : (string) json_encode($value);
};
$existingRecipients = $stored('recipient_fields');
$existingFailureRecipients = $stored('failure_recipient_fields');

// A recipients table (the template's, or its failure notice's), and the line that shows while no one is in To (P29)
$recipientTable = function (string $prefix, string $button) {
    ?>
    <table class="table table-sm rf-dense-table recipient-table" id="<?php echo $prefix; ?>RecipientTable">
        <thead>
            <tr>
                <th scope="col"><?php echo Text::_('COM_REGFORMS_EMAIL_RCPT_QUESTION'); ?></th>
                <th scope="col"><?php echo Text::_('COM_REGFORMS_EMAIL_RCPT_SEND_AS'); ?></th>
                <th scope="col" class="rf-actions-col"><?php echo Text::_('COM_REGFORMS_EMAIL_RCPT_ACTIONS'); ?></th>
            </tr>
        </thead>
        <tbody id="<?php echo $prefix === 'recipient' ? 'recipientRows' : $prefix . 'RecipientRows'; ?>">
        </tbody>
    </table>
    <button type="button" class="btn btn-sm btn-primary" id="<?php echo $button; ?>">
        <span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_REGFORMS_EMAIL_ADD_RECIPIENT'); ?>
    </button>
    <?php
};
$noTo = fn (string $id) => '<p class="small rf-admin-warning-text regforms-hidden" id="' . $id . '" role="status">' . Text::_('COM_REGFORMS_EMAIL_NO_TO_YET') . '</p>';
?>

<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) ($this->item->id ?? 0)); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">
    <?php if ($this->locked) : ?><fieldset class="rf-locked" disabled><?php endif; ?>

    <div class="row">
        <div class="col-lg-8">
            <fieldset class="options-form">
                <legend><?php echo Text::_('COM_REGFORMS_EMAILTEMPLATE_DETAILS'); ?></legend>

                <?php echo $this->form->renderField('event'); ?>
                <?php echo $this->form->renderField('subject'); ?>
                <?php echo $this->form->renderField('body'); ?>
                <?php echo $this->form->renderField('enabled'); ?>
            </fieldset>

            <fieldset class="options-form mt-3" id="recipientSection">
                <legend><?php echo Text::_('COM_REGFORMS_EMAIL_RECIPIENTS'); ?></legend>
                <p class="small text-muted"><?php echo Text::_('COM_REGFORMS_EMAIL_RECIPIENTS_DESC'); ?></p>

                <div class="mb-3" id="recipientEditor">
                    <?php $recipientTable('recipient', 'addRecipientBtn'); ?>
                </div>
                <?php echo $this->form->renderField('fixed_to'); ?>
                <?php echo $this->form->renderField('fixed_bcc'); ?>
                <?php echo $noTo('recipientNoTo'); ?>

                <textarea name="jform[recipient_fields]" id="jform_recipient_fields" class="d-none"><?php echo $this->escape($existingRecipients); ?></textarea>
            </fieldset>

            <fieldset class="options-form mt-3" id="failureSection">
                <legend><?php echo Text::_('COM_REGFORMS_EMAIL_FAILURES'); ?></legend>
                <p class="small text-muted"><?php echo Text::sprintf('COM_REGFORMS_EMAIL_FAILURES_INTRO', \Joomla\Component\Regforms\Site\Service\FailureNotice::MAX_AGE_HOURS); ?></p>
                <?php echo $this->form->renderField('failure_enabled'); ?>
                <div id="failureFields">
                    <?php echo $this->form->renderField('failure_subject'); ?>
                    <?php echo $this->form->renderField('failure_body'); ?>
                    <h3 class="h6 mt-3"><?php echo Text::_('COM_REGFORMS_EMAIL_NOTICE_RECIPIENTS'); ?></h3>
                    <div class="mb-3" id="failureRecipientEditor">
                        <?php $recipientTable('failure', 'addFailureRecipientBtn'); ?>
                    </div>
                    <?php echo $this->form->renderField('failure_fixed_to'); ?>
                    <?php echo $this->form->renderField('failure_fixed_bcc'); ?>
                    <?php echo $noTo('failureNoTo'); ?>
                </div>
                <textarea name="jform[failure_recipient_fields]" id="jform_failure_recipient_fields" class="d-none"><?php echo $this->escape($existingFailureRecipients); ?></textarea>
            </fieldset>
        </div>

        <div class="col-lg-4">
            <fieldset class="options-form rf-placeholders">
                <legend><?php echo Text::_('COM_REGFORMS_EMAIL_PLACEHOLDERS'); ?></legend>
                <p class="small text-muted mb-0"><?php echo Text::_('COM_REGFORMS_EMAIL_PLACEHOLDERS_INTRO'); ?></p>
            </fieldset>

            <?php if (!empty($placeholders['ownCode'])) : ?>
                <fieldset class="options-form rf-placeholders mt-2">
                    <legend><?php echo Text::sprintf('COM_REGFORMS_EMAIL_PH_THIS_FORM', $this->escape($placeholders['ownTitle'])); ?></legend>
                    <?php if (!empty($placeholders['own'])) : ?>
                        <?php echo $heading('COM_REGFORMS_EMAIL_PH_ANSWERS'); ?>
                        <div class="mb-2">
                            <?php foreach ($placeholders['own'] as $field) {
                                foreach ($keysOf($field) as $i => $key) {
                                    $button('[[' . $key . ']]', $key, $i ? Text::sprintf('COM_REGFORMS_EMAIL_PH_ONE_COLUMN', $field->label) : $field->label);
                                }
                            } ?>
                        </div>
                    <?php endif; ?>
                    <div class="rf-advanced-part">
                        <?php echo $heading('COM_REGFORMS_EMAIL_PH_LISTS'); ?>
                        <?php
                        $button('[[#list:' . $placeholders['ownCode'] . ']]', '#list', Text::_('COM_REGFORMS_EMAIL_PH_LIST'), true);
                        $button('[[#changes]]', '#changes', Text::_('COM_REGFORMS_EMAIL_PH_CHANGES'), true);
                        ?>
                    </div>
                    <div class="rf-advanced-part">
                        <?php echo $heading('COM_REGFORMS_EMAIL_PH_LINKS'); ?>
                        <?php
                        $button('[[editURL]]', 'editURL', Text::_('COM_REGFORMS_EMAIL_PH_EDITURL'), true, '<a href="[[editURL]]">…</a>');
                        $button('[[baseURL]]', 'baseURL', Text::_('COM_REGFORMS_EMAIL_PH_BASEURL'), true);
                        // #linkedFormURL keeps its code in the label: several linked forms share this part
                        foreach ($placeholders['children'] ?? [] as $child) {
                            if ($child['relationshipType'] === 'linked') {
                                $button('[[#linkedFormURL:' . $child['code'] . ']]', '#linkedFormURL:' . $child['code'], Text::sprintf('COM_REGFORMS_EMAIL_PH_LINKED', $child['title']), true);
                            }
                        }
                        ?>
                    </div>
                </fieldset>
            <?php endif; ?>

            <?php foreach ($placeholders['parents'] ?? [] as $parentIdx => $parentForm) : ?>
                <fieldset class="options-form rf-placeholders mt-2">
                    <legend>
                        <?php echo Text::_($parentIdx === 0 ? 'COM_REGFORMS_EMAIL_PH_ATTACHED_TO' : 'COM_REGFORMS_EMAIL_PH_FURTHER_UP'); ?>
                        <span class="badge rf-chip rf-tag"><?php echo $this->escape($parentForm['code']); ?></span>
                        <?php echo $this->escape($parentForm['title']); ?>
                    </legend>
                    <?php if (!empty($parentForm['fields'])) : ?>
                        <?php echo $heading('COM_REGFORMS_EMAIL_PH_ANSWERS'); ?>
                        <div class="mb-2">
                            <?php foreach ($parentForm['fields'] as $field) {
                                foreach ($keysOf($field) as $i => $key) {
                                    $what = $i ? Text::sprintf('COM_REGFORMS_EMAIL_PH_ONE_COLUMN', $field->label) : $field->label;
                                    $button('[[' . $parentForm['code'] . ':' . $key . ']]', $key, Text::sprintf('COM_REGFORMS_EMAIL_PH_FROM', $what, $parentForm['title']));
                                }
                            } ?>
                        </div>
                    <?php endif; ?>
                    <div class="rf-advanced-part">
                        <?php echo $heading('COM_REGFORMS_EMAIL_PH_LISTS'); ?>
                        <?php $button('[[#list:' . $parentForm['code'] . ']]', '#list', Text::sprintf('COM_REGFORMS_EMAIL_PH_LIST_OF', $parentForm['title']), true); ?>
                    </div>
                </fieldset>
            <?php endforeach; ?>

            <?php // Sub-forms only: a linked form is not filled in yet when this email goes (P33)
            foreach (array_filter($placeholders['children'] ?? [], fn ($c) => $c['relationshipType'] === 'sub_form') as $child) : ?>
                <fieldset class="options-form rf-placeholders mt-2">
                    <legend><?php echo Text::sprintf('COM_REGFORMS_EMAIL_PH_SUB_FORM', $this->escape($child['title'])); ?></legend>
                    <?php if (!empty($child['fields'])) : ?>
                        <?php
                        echo $heading('COM_REGFORMS_EMAIL_PH_REPEAT');
                        $first = $keysOf($child['fields'][0])[0];
                        $button('[[#each:' . $child['code'] . "]]\n\n[[/each]]", '#each', Text::sprintf('COM_REGFORMS_EMAIL_PH_EACH', $child['title']), true,
                            '[[#each:' . $child['code'] . ']] [[' . $first . ']]<br> [[/each]]');
                        $button('[[#table:' . $child['code'] . ']]', '#table', Text::sprintf('COM_REGFORMS_EMAIL_PH_TABLE', $child['title']), true);
                        ?>
                        <div class="rf-advanced-part">
                            <?php echo $heading('COM_REGFORMS_EMAIL_PH_ANSWERS_EACH'); ?>
                            <div class="mb-2">
                                <?php foreach ($child['fields'] as $field) {
                                    $button('[[' . $field->name . ']]', $field->name, $field->label);
                                } ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </fieldset>
            <?php endforeach; ?>

            <fieldset class="options-form rf-placeholders mt-2" id="failurePlaceholders">
                <legend><?php echo Text::_('COM_REGFORMS_EMAIL_FAILURES'); ?></legend>
                <p class="small text-muted mb-2"><?php echo Text::_('COM_REGFORMS_EMAIL_PH_FAILURE_ONLY'); ?></p>
                <?php foreach (\Joomla\Component\Regforms\Site\Service\FailureNotice::PLACEHOLDERS as $name => $descriptionKey) {
                    $button('[[' . $name . ']]', $name, Text::_($descriptionKey), true);
                } ?>
            </fieldset>
        </div>
    </div>

    <?php if ($this->locked) : ?></fieldset><?php endif; ?>
    <?php echo $this->form->renderField('id'); ?>
    <input type="hidden" name="jform[form_definition_id]" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="form_definition_id" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
