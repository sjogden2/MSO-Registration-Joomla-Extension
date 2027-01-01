<?php defined('_JEXEC') or die; ?>

<div class="question" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="<?= $type ?>">
    <h2 class="questionTitle"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></h2>
    <p class="helpText" id="<?= $qId ?>-help"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <p class="questionError" id="<?= $qId ?>-error"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_FIELD_ERROR') ?></p>
</div>