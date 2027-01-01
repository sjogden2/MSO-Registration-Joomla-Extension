<?php defined('_JEXEC') or die;
/**
 * Multi-column question (MULTI_COLUMN): a dropdown of the table's rows, "School — 30 — Alternate". The option value
 * is the row's key; the server stores the whole row (site/src/Service/MultiColumn.php).
 */
$required = !empty($question['required']);
$choices = $question['choices'] ?? [];
$selected = (string) ($question['answer'] ?? '');
// Option limits (13b step 5b): by row key; a full row is marked and cannot be chosen, unless it is the saved answer
$optionLimits = $question['optionLimits'] ?? [];
$optionCounts = $question['optionCounts'] ?? [];
?>
<div class="question" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="<?= $type ?>">
    <label class="questionTitle<?= $required ? ' required' : '' ?>" for="<?= $qId ?>"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <select id="<?= $qId ?>" name="<?= $qId ?>"<?= $required ? ' required' : '' ?>>
        <option disabled<?= $selected === '' ? ' selected' : '' ?> hidden></option>
        <?php foreach ($choices as $choice) :
            $limit = (int) ($optionLimits[$choice['value']] ?? 0);
            $isFull = $limit > 0 && (int) ($optionCounts[$choice['value']] ?? 0) >= $limit;
            $isSelected = $choice['value'] === $selected;
        ?>
            <option value="<?= htmlspecialchars($choice['value'], ENT_QUOTES, 'UTF-8') ?>"<?= $isSelected ? ' selected' : '' ?><?= $isFull && !$isSelected ? ' disabled' : '' ?>><?= htmlspecialchars($choice['text'], ENT_QUOTES, 'UTF-8') . ($isFull ? ' (Full)' : '') ?></option>
        <?php endforeach; ?>
    </select>
    <?php if (!empty($question['staleText'])) : ?>
        <p class="helpText multiColumnStale"><?= htmlspecialchars(\Joomla\CMS\Language\Text::sprintf('COM_REGFORMS_MC_STALE', $question['staleText']), ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <p class="questionError"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_FIELD_ERROR') ?></p>
</div>
