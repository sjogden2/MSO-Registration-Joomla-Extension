<?php defined('_JEXEC') or die; ?>
<div class="question" data-field-type="IMAGE">
    <?php if (!empty($question['title'])) : ?>
        <label class="questionTitle"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php endif; ?>
    <?php if (!empty($question['mediaUrl'])) : ?>
        <img src="<?= htmlspecialchars($question['mediaUrl'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($question['title'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="max-width: 100%;">
    <?php endif; ?>
</div>
