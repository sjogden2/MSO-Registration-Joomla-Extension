<?php defined('_JEXEC') or die;
$required = !empty($question['required']);
$min = (int) ($question['min'] ?? 1);
$max = (int) ($question['max'] ?? 5);
$selected = isset($question['answer']) ? explode(' | ', $question['answer']) : [];
?>
<div class="question" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="<?= $type ?>">
    <label class="questionTitle<?= $required ? ' required' : '' ?>"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <div>
        <?php if (!empty($question['scaleLabelLow'])) : ?>
            <div><?= htmlspecialchars($question['scaleLabelLow'], ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php for ($i = $min; $i <= $max; $i++) : ?>
            <input type="radio" name="<?= $qId ?>" value="<?= $i ?>"<?= $required ? ' required' : '' ?><?= in_array((string) $i, $selected) ? ' checked' : '' ?>>
            <span><?= $i ?> </span>
        <?php endfor; ?>
        <?php if (!empty($question['scaleLabelHigh'])) : ?>
            <div><?= htmlspecialchars($question['scaleLabelHigh'], ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
    </div>
    <p class="questionError"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_FIELD_ERROR') ?></p>
</div>
