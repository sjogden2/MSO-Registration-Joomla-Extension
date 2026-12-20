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
// legend names the form), the tooltip starts with the exact placeholder.
$button = function (string $placeholder, string $label, string $description): void {
    $shown = str_starts_with($placeholder, '[[#each:') ? strtok($placeholder, "\n") . ' … [[/each]]' : $placeholder;
    ?>
    <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
            data-placeholder="<?php echo htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8'); ?>"
            title="<?php echo htmlspecialchars($shown . ' — ' . $description, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></button>
    <?php
};

// Decode existing recipient fields for display
$existingRecipients = '';
if (!empty($this->item->recipient_fields)) {
    $decoded = is_string($this->item->recipient_fields) ? $this->item->recipient_fields : json_encode($this->item->recipient_fields, JSON_PRETTY_PRINT);
    $existingRecipients = $decoded;
}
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

            <fieldset class="options-form mt-3">
                <legend>Recipients</legend>
                <p class="small text-muted">
                    Who receives this email: the answers to recipient questions (email questions of this form or the
                    forms above it) and any fixed addresses, each in To or BCC. At least one To recipient is needed;
                    an entry with no To address gets no email.
                </p>

                <div class="mb-3" id="recipientEditor">
                    <table class="table table-sm rf-dense-table" id="recipientTable">
                        <thead>
                            <tr>
                                <th>Field</th>
                                <th>Send as</th>
                                <th class="rf-actions-col">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="recipientRows">
                            <!-- Populated by JS -->
                        </tbody>
                    </table>
                    <button type="button" class="btn btn-sm btn-primary" id="addRecipientBtn">
                        <span class="icon-plus" aria-hidden="true"></span> Add Recipient
                    </button>
                </div>
                <?php echo $this->form->renderField('fixed_to'); ?>
                <?php echo $this->form->renderField('fixed_bcc'); ?>

                <!-- Hidden field for serialized JSON -->
                <textarea name="jform[recipient_fields]" id="jform_recipient_fields" class="d-none"><?php echo $this->escape($existingRecipients); ?></textarea>
            </fieldset>
        </div>

        <div class="col-lg-4">
            <fieldset class="options-form">
                <legend>Available Placeholders</legend>
                <p class="small text-muted">Click to insert into subject or body. Block placeholders cannot be used in the subject line.</p>
            </fieldset>

            <?php if (!empty($placeholders['own'])) : ?>
                <fieldset class="options-form mt-2">
                    <legend>This Form: <?php echo $this->escape($placeholders['ownTitle']); ?></legend>
                    <div class="mb-2">
                        <?php foreach ($placeholders['own'] as $field) {
                            $button('[[' . $field->name . ']]', $field->name, $field->label);
                        } ?>
                    </div>
                    <h6 class="mt-2">Block Placeholders</h6>
                    <div class="mb-2">
                        <?php
                        $button('[[#list:' . $placeholders['ownCode'] . ']]', '#list', 'Generates a list of all field values for this form (' . $placeholders['ownTitle'] . ')');
                        $button('[[editURL]]', 'editURL', 'Link for the submitter to edit their response');
                        $button('[[baseURL]]', 'baseURL', 'Registration page URL');
                        // #linkedFormURL keeps its code: several linked forms share this section
                        foreach ($placeholders['children'] ?? [] as $child) {
                            if ($child['relationshipType'] === 'linked') {
                                $button('[[#linkedFormURL:' . $child['code'] . ']]', '#linkedFormURL:' . $child['code'], "Generates a URL for the linked form '" . $child['title'] . "'");
                            }
                        }
                        ?>
                    </div>
                </fieldset>
            <?php endif; ?>

            <?php foreach ($placeholders['parents'] ?? [] as $parentIdx => $parentForm) : ?>
                <fieldset class="options-form mt-2">
                    <legend>
                        <?php echo $parentIdx === 0 ? 'Parent' : 'Ancestor'; ?>
                        <span class="badge rf-chip rf-tag"><?php echo $this->escape($parentForm['code']); ?></span>
                        <?php echo $this->escape($parentForm['title']); ?>
                    </legend>
                    <?php if (!empty($parentForm['fields'])) : ?>
                        <div class="mb-2">
                            <?php foreach ($parentForm['fields'] as $field) {
                                $button('[[' . $parentForm['code'] . ':' . $field->name . ']]', $field->name, $field->label . ', from ' . $parentForm['title']);
                            } ?>
                        </div>
                    <?php endif; ?>
                    <h6 class="mt-2">Block Placeholders</h6>
                    <div class="mb-2">
                        <?php $button('[[#list:' . $parentForm['code'] . ']]', '#list', 'Generates a list of all field values for ' . $parentForm['title']); ?>
                    </div>
                </fieldset>
            <?php endforeach; ?>

            <?php
            $subformChildren = array_filter($placeholders['children'] ?? [], fn($c) => $c['relationshipType'] === 'sub_form');
            foreach ($subformChildren as $child) : ?>
                <fieldset class="options-form mt-2">
                    <legend>Child: <?php echo $this->escape($child['title']); ?>
                        <span class="badge rf-chip rf-tag">
                            <?php echo $child['relationshipType'] === 'sub_form' ? 'Sub-form' : 'Linked'; ?>
                        </span>
                    </legend>
                    <?php if (!empty($child['fields'])) : ?>
                        <h6>Block Placeholders</h6>
                        <div class="mb-2">
                            <?php
                            $button('[[#table:' . $child['code'] . ']]', '#table', "Auto-generates an HTML table of all entries for '" . $child['title'] . "'");
                            $button('[[#each:' . $child['code'] . "]]\n\n[[/each]]", '#each', "Iterate over entries for '" . $child['title'] . "'");
                            ?>
                        </div>
                        <div class="mb-2">
                            <?php if ($child['relationshipType'] === 'sub_form') : ?>
                                <span class="small text-muted">Fields (use inside #each block):</span><br>
                            <?php endif; ?>
                            <?php foreach ($child['fields'] as $field) {
                                $button('[[' . $field->name . ']]', $field->name, $field->label);
                            } ?>
                        </div>
                    <?php endif; ?>
                </fieldset>
            <?php endforeach; ?>

            <fieldset class="options-form mt-3">
                <legend>Event Types</legend>
                <dl class="small">
                    <dt>On Submit</dt>
                    <dd class="text-muted">Sent when this form is first submitted.</dd>
                    <dt>On Edit</dt>
                    <dd class="text-muted">Sent when an existing submission is edited.</dd>
                </dl>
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
