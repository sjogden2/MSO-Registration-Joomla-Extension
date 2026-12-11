<?php defined('_JEXEC') or die;
// Answer from an earlier form (#78): read-only, never posted (no input), "—" when the answer above is empty or hidden
$value = (string) ($question['displayValue'] ?? '');
?>
<div class="question displayQuestion" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="DISPLAY">
    <p class="questionTitle" id="<?= $qId ?>-title"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText" id="<?= $qId ?>-help"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <p class="displayAnswer" aria-labelledby="<?= $qId ?>-title"><?= htmlspecialchars($value !== '' ? $value : "\u{2014}", ENT_QUOTES, 'UTF-8') ?></p>
</div>
