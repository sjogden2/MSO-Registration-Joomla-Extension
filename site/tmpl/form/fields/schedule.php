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
        <?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_SCHED_LOADING') ?>
    </div>

    <div class="schedule-container regforms-hidden">
        <!-- Populated by schedule-timeline.js after AJAX load -->
    </div>

    <div class="schedule-empty-state regforms-hidden">
        <p class="text-muted"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_SCHED_NO_STUDENTS') ?></p>
    </div>

    <div class="schedule-error regforms-hidden">
        <p class="text-danger"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_SCHED_LOAD_FAILED') ?></p>
    </div>

    <input type="text"
           id="<?= $qId ?>"
           class="schedule-value"
           name="schedule_<?= $fieldId ?>"
           value="<?= htmlspecialchars($existingAnswer, ENT_QUOTES, 'UTF-8') ?>"
           <?= $required ? 'required' : '' ?>>

    <p class="questionError"></p>
</div>
