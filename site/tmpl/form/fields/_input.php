<?php
/**
 * Shared partial for simple input field types.
 * Expects: $question, $qId, $inputType, $fieldType, $extraAttrs (optional), $isTextarea (optional)
 */
defined('_JEXEC') or die;
$answer = htmlspecialchars($question['answer'] ?? '', ENT_QUOTES, 'UTF-8');
$required = !empty($question['required']);
$hasHelp = !empty($question['helpText']);
$ariaDescribedBy = ($hasHelp ? $qId . '-help ' : '') . $qId . '-error';
?>
<div class="question" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="<?= $fieldType ?>">
    <label class="questionTitle<?= $required ? ' required' : '' ?>" for="<?= $qId ?>"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php if ($hasHelp) : ?>
        <p class="helpText" id="<?= $qId ?>-help"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <?php if (!empty($isTextarea)) : ?>
        <textarea id="<?= $qId ?>" name="<?= $qId ?>" rows="4"<?= $required ? ' required' : '' ?> aria-describedby="<?= $ariaDescribedBy ?>"><?= $answer ?></textarea>
    <?php else : ?>
        <input type="<?= $inputType ?>" id="<?= $qId ?>" name="<?= $qId ?>"<?= $required ? ' required' : '' ?><?= $answer !== '' ? ' value="' . $answer . '"' : '' ?><?= !empty($extraAttrs) ? ' ' . $extraAttrs : '' ?> aria-describedby="<?= $ariaDescribedBy ?>">
    <?php endif; ?>
    <p class="questionError" id="<?= $qId ?>-error"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_FIELD_ERROR') ?></p>
</div>
