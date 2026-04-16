<?php defined('_JEXEC') or die;
$isFK = ($type === 'UUID-FK');
$name = $isFK ? 'parent_uuid' : 'uuid';

// For UUID: generate value unless in a template (JS will fill it) or editing (pre-filled)
// For UUID-FK: value comes from answer (editing) or will be set by JS from fkValue
$value = '';
if (!empty($question['answer'])) {
    $value = $question['answer'];
} elseif (!$isFK && !$isTemplate) {
    // Generate a UUID server-side for the primary form
    $value = sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
}
?>
<div class="question uuid" data-field-type="<?= $type ?>" style="display: none;">
    <input type="hidden" id="<?= $qId ?>" name="<?= $name ?>" value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>">
</div>
