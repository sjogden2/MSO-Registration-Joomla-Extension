<?php defined('_JEXEC') or die;
$required = !empty($question['required']);
$fieldId = (int) ($question['fieldId'] ?? 0);
$schedConfig = $question['scheduleConfig'] ?? [];
$existingAnswer = $question['answer'] ?? '';
?>
<div class="question schedule-question"
     data-field-id="<?= $fieldId ?>"
     data-field-type="SCHEDULE"
     data-schedule-config='<?= htmlspecialchars(json_encode($schedConfig), ENT_QUOTES, 'UTF-8') ?>'>

    <label class="questionTitle<?= $required ? ' required' : '' ?>" for="<?= $qId ?>">
        <?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?>
    </label>

    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>

    <div class="schedule-loading">
        <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
        Loading schedule data...
    </div>

    <div class="schedule-container" style="display:none;">
        <!-- Populated by schedule-mobiscroll.js after AJAX load -->
    </div>

    <div class="schedule-empty-state" style="display:none;">
        <p class="text-muted">No students are signed up for this event.</p>
    </div>

    <div class="schedule-error" style="display:none;">
        <p class="text-danger">Failed to load schedule data. Please refresh and try again.</p>
    </div>

    <input type="text"
           id="<?= $qId ?>"
           class="schedule-value"
           name="schedule_<?= $fieldId ?>"
           value="<?= htmlspecialchars($existingAnswer, ENT_QUOTES, 'UTF-8') ?>"
           <?= $required ? 'required' : '' ?>>

    <p class="questionError"></p>
</div>
