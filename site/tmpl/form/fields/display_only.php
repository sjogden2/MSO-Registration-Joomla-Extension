<?php defined('_JEXEC') or die;
// Display only (#78): the earlier form's current answer, read-only; no input, so nothing is sent; "—" when empty
$value = (string) ($question['displayValue'] ?? '');
?>
<div class="question displayQuestion" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="<?= htmlspecialchars((string) $type, ENT_QUOTES, 'UTF-8') ?>" data-display-only="1">
    <p class="questionTitle" id="<?= $qId ?>-title"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText" id="<?= $qId ?>-help"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <p class="displayAnswer" aria-labelledby="<?= $qId ?>-title"><?= htmlspecialchars($value !== '' ? $value : "\u{2014}", ENT_QUOTES, 'UTF-8') ?></p>
    <p class="questionError" id="<?= $qId ?>-error"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_FIELD_ERROR') ?></p>
</div>
