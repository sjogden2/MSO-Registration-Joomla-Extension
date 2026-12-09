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

// Decode existing recipient fields for display
$existingRecipients = '';
if (!empty($this->item->recipient_fields)) {
    $decoded = is_string($this->item->recipient_fields) ? $this->item->recipient_fields : json_encode($this->item->recipient_fields, JSON_PRETTY_PRINT);
    $existingRecipients = $decoded;
}
?>

<form action="<?php echo Route::_('index.php?option=com_regforms&layout=edit&id=' . (int) ($this->item->id ?? 0)); ?>"
      method="post" name="adminForm" id="adminForm" class="form-validate">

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
                    Select which email/phone fields should receive this email.
                </p>

                <div class="mb-3" id="recipientEditor">
                    <table class="table table-sm rf-dense-table" id="recipientTable">
                        <thead>
                            <tr>
                                <th>Field</th>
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
                        <?php foreach ($placeholders['own'] as $field) : ?>
                            <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                    data-placeholder="[[<?php echo $this->escape($field->name); ?>]]"
                                    title="<?php echo $this->escape($field->label); ?>">
                                <?php echo $this->escape($field->name); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <h6 class="mt-2">Block Placeholders</h6>
                    <div class="mb-2">
                        <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                data-placeholder="[[#list:<?php echo $this->escape($placeholders['ownCode']); ?>]]"
                                title="Generates a list of all field values for this form (<?php echo $this->escape($placeholders['ownTitle']); ?>)">
                            #list:<?php echo $this->escape($placeholders['ownCode']); ?>
                        </button>
                        <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                data-placeholder="[[editURL]]"
                                title="Link for the submitter to edit their response">
                            editURL
                        </button>
                        <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                data-placeholder="[[baseURL]]"
                                title="Registration page URL">
                            baseURL
                        </button>
                        <?php
                        $linkedChildren = array_filter($placeholders['children'] ?? [], fn($c) => $c['relationshipType'] === 'linked');
                        foreach ($linkedChildren as $child) : ?>
                            <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                    data-placeholder="[[#linkedFormURL:<?php echo $this->escape($child['code']); ?>]]"
                                    title="Generates a URL for the linked form '<?php echo $this->escape($child['title']); ?>'">
                                #linkedFormURL:<?php echo $this->escape($child['code']); ?>
                            </button>
                        <?php endforeach; ?>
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
                            <?php foreach ($parentForm['fields'] as $field) : ?>
                                <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                        data-placeholder="[[<?php echo $this->escape($parentForm['code'] . ':' . $field->name); ?>]]"
                                        title="<?php echo $this->escape($field->label); ?> (from <?php echo $this->escape($parentForm['title']); ?>)">
                                    <?php echo $this->escape($parentForm['code'] . ':' . $field->name); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <h6 class="mt-2">Block Placeholders</h6>
                    <div class="mb-2">
                        <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                data-placeholder="[[#list:<?php echo $this->escape($parentForm['code']); ?>]]"
                                title="Generates a list of all field values for <?php echo $this->escape($parentForm['title']); ?>">
                            #list:<?php echo $this->escape($parentForm['code']); ?>
                        </button>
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
                            <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                    data-placeholder="[[#table:<?php echo $this->escape($child['code']); ?>]]"
                                    title="Auto-generates an HTML table of all entries for '<?php echo $this->escape($child['title']); ?>'">
                                #table:<?php echo $this->escape($child['code']); ?>
                            </button>
                            <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                    data-placeholder="[[#each:<?php echo $this->escape($child['code']); ?>]]&#10;&#10;[[/each]]"
                                    title="Iterate over entries for '<?php echo $this->escape($child['title']); ?>'">
                                #each:<?php echo $this->escape($child['code']); ?>
                            </button>
                        </div>
                        <div class="mb-2">
                            <?php if ($child['relationshipType'] === 'sub_form') : ?>
                                <span class="small text-muted">Fields (use inside #each block):</span><br>
                            <?php endif; ?>
                            <?php foreach ($child['fields'] as $field) : ?>
                                <button type="button" class="btn btn-sm rf-btn mb-1 placeholder-btn"
                                        data-placeholder="[[<?php echo $this->escape($field->name); ?>]]"
                                        title="<?php echo $this->escape($field->label); ?>">
                                    <?php echo $this->escape($field->name); ?>
                                </button>
                            <?php endforeach; ?>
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

    <?php echo $this->form->renderField('id'); ?>
    <input type="hidden" name="jform[form_definition_id]" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="form_definition_id" value="<?php echo (int) $this->formDefinitionId; ?>">
    <input type="hidden" name="task" value="">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
