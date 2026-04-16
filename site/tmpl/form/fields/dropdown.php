<?php defined('_JEXEC') or die;
$required = !empty($question['required']);
$options = $question['options'] ?? [];
$selected = isset($question['answer']) ? explode(' | ', $question['answer']) : [];
$optionLimits = $question['optionLimits'] ?? [];
$optionCounts = $question['optionCounts'] ?? [];
?>
<div class="question" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="<?= $type ?>">
    <label class="questionTitle<?= $required ? ' required' : '' ?>" for="<?= $qId ?>"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <select id="<?= $qId ?>" name="<?= $qId ?>"<?= $required ? ' required' : '' ?>>
        <option disabled<?= empty($selected) ? ' selected' : '' ?> hidden></option>
        <?php foreach ($options as $option) :
            $escaped = htmlspecialchars($option, ENT_QUOTES, 'UTF-8');
            $limit = $optionLimits[$option] ?? 0;
            $count = $optionCounts[$option] ?? 0;
            $isFull = ($limit > 0 && $count >= $limit);
            $remaining = $limit > 0 ? ($limit - $count) : null;
            $label = $escaped;
            if ($remaining !== null) {
                $label .= $isFull ? ' (Full)' : ''; //' (' . $remaining . ' left)';
            }
        ?>
            <option value="<?= $escaped ?>"<?= in_array($option, $selected) ? ' selected' : '' ?><?= $isFull && !in_array($option, $selected) ? ' disabled' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
    </select>
    <p class="questionError">Something went wrong.</p>
</div>
