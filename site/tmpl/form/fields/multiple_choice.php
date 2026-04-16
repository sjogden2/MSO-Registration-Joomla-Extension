<?php defined('_JEXEC') or die;
$required = !empty($question['required']);
$options = $question['options'] ?? [];
$selected = isset($question['answer']) ? explode(' | ', $question['answer']) : [];
$optionLimits = $question['optionLimits'] ?? [];
$optionCounts = $question['optionCounts'] ?? [];
?>
<div class="question" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="MULTIPLE_CHOICE">
    <label class="questionTitle<?= $required ? ' required' : '' ?>"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <div>
        <?php foreach ($options as $i => $option) :
            $optionId = $qId . '-o' . $i;
            $escaped = htmlspecialchars($option, ENT_QUOTES, 'UTF-8');
            $limit = $optionLimits[$option] ?? 0;
            $count = $optionCounts[$option] ?? 0;
            $isFull = ($limit > 0 && $count >= $limit);
            $remaining = $limit > 0 ? ($limit - $count) : null;
        ?>
            <div class="optionWrapper<?= $isFull ? ' optionFull' : '' ?>">
                <input type="radio" id="<?= $optionId ?>" name="<?= $qId ?>" value="<?= $escaped ?>"<?= $required ? ' required' : '' ?><?= in_array($option, $selected) ? ' checked' : '' ?><?= $isFull && !in_array($option, $selected) ? ' disabled' : '' ?>>
                <label for="<?= $optionId ?>"><?= $escaped ?></label>
                <!-- <?php if ($remaining !== null) : ?>
                    <span class="optionRemaining"><?= $isFull ? '(Full)' : '(' . $remaining . ' left)' ?></span>
                <?php endif; ?> -->
            </div>
        <?php endforeach; ?>
    </div>
    <p class="questionError">Something went wrong.</p>
</div>
