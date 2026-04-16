<?php defined('_JEXEC') or die; ?>
<div class="question" data-field-type="VIDEO">
    <?php if (!empty($question['title'])) : ?>
        <label class="questionTitle"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php endif; ?>
    <?php if (!empty($question['mediaUrl'])) : ?>
        <iframe src="<?= htmlspecialchars($question['mediaUrl'], ENT_QUOTES, 'UTF-8') ?>" width="560" height="315" frameborder="0" allowfullscreen></iframe>
    <?php endif; ?>
</div>
