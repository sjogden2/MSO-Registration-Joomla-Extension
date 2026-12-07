<?php defined('_JEXEC') or die;
$isFK = ($type === 'UUID-FK');
$name = $isFK ? 'parent_uuid' : 'uuid';

// For UUID: generate value unless in a template (JS will fill it) or editing (pre-filled)
// For UUID-FK: value comes from answer (editing) or will be set by JS from fkValue
$value = '';
if (!empty($question['answer'])) {
    $value = $question['answer'];
} elseif (!$isFK && !$isTemplate) {
    // Generate a UUID server-side for the primary form (CSPRNG: the UUID is the access link)
    $value = \Joomla\Component\Regforms\Site\Service\SubmissionValidator::newUuid();
}
?>
<div class="question uuid" data-field-type="<?= $type ?>" style="display: none;">
    <input type="hidden" id="<?= $qId ?>" name="<?= $name ?>" value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>">
</div>
