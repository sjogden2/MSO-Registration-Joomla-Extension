<?php

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;

/**
 * Unified form template — renders any form based on formDefinitionId.
 * Primary form fields are server-rendered. Sub-form fields use <template>
 * elements that JavaScript clones when the user adds entries.
 *
 * @var \Joomla\Component\Regforms\Site\View\Form\HtmlView $this
 */

require_once __DIR__ . '/fields/_render.php';

$tournament = $this->tournament;
$isEdit = $this->isEdit;
$fkValue = $this->fkValue;
$formDefinitionId = $this->formDefinitionId;
$primaryFormData = $this->primaryFormData;
// live / test (draft, managers) / manager (closed, managers): submittable; locked (closed): fields disabled, nothing to submit
$displayMode = $this->displayMode;
$isLive = $this->canWrite;
$isLocked = $displayMode === TournamentStatus::MODE_LOCKED;
$statusNotice = TournamentStatus::notice($displayMode);

// Build sub-forms list from child definitions
$subForms = [];
foreach ($this->subFormStructures as $childId => $structure) {
    $subForms[] = [
        'id' => (int) $childId,
        'title' => $structure['formTitle'],
        'maxInstances' => (int) $structure['maxInstances'],
        'relationshipType' => $structure['relationshipType'],
    ];
}

// JS config — only metadata needed for orchestration, not full question definitions
$jsConfig = [
    'tournamentId' => $tournament->id,
    'isEdit' => $isEdit,
    'submissionUuid' => $this->submissionUuid,
    'fkValue' => $fkValue,
    'ajaxUrl' => Uri::base() . 'index.php?option=com_regforms&format=json',
    'subForms' => $isLocked ? [] : $subForms,
    'returnTo' => $this->returnTo,
    'hasCaptcha' => $this->captchaHtml !== '',
    'displayMode' => $displayMode,
    'csrfToken' => $this->csrfToken,
    'blockClash' => $this->blockClash,
];
// Flags keep '<', '&' and quotes out of the inline <script> (user data can appear in config)
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>

<div class="com-regforms">
<div id="titleSection">
    <h1 id="formTitle"><?= $this->escape($primaryFormData['formTitle']) ?></h1>
    <?php if (!empty($primaryFormData['formDescription'])) : ?>
        <div id="formDescription"><?= HTMLHelper::_('content.prepare', $primaryFormData['formDescription']); ?></div>
    <?php endif; ?>
</div>

<?php if ($this->unavailableMessage !== '') : ?>
<p class="regforms-status-notice" role="status"><?= $this->escape($this->unavailableMessage) ?></p>
<?php else : ?>
<?php if ($statusNotice !== '') : ?>
<p class="regforms-status-notice regforms-status-notice--<?= $this->escape($displayMode) ?>" role="status"><?= $this->escape($statusNotice) ?></p>
<?php endif; ?>
<form id="regForm" novalidate onsubmit="event.preventDefault();">
    <fieldset class="regforms-questions"<?= $isLocked ? ' disabled' : '' ?>>
    <div id="primaryQuestions"
         data-form-definition-id="<?= (int) $primaryFormData['formDefinitionId'] ?>"
         data-entity-type="<?= $this->escape($primaryFormData['relationshipType']) ?>">
        <?= renderQuestions($primaryFormData['questions'], 'primary') ?>
    </div>

    <?php foreach ($subForms as $sf) :
        $sfStructure = $this->subFormStructures[$sf['id']];
    ?>
        <?php if (!$isLocked) : ?>
        <template id="subFormTemplate_<?= $sf['id'] ?>"
                  data-form-definition-id="<?= $sf['id'] ?>"
                  data-entity-type="<?= $this->escape($sf['relationshipType']) ?>">
            <div class="sub-form-entry">
                <h2 class="subFormTitle">__TITLE__</h2>
                <?= renderQuestions($sfStructure['questions'], '__PREFIX__', true) ?>
                <button class="deleteStudentButton deleteBtn" type="button"><?= $this->escape(Text::sprintf('COM_REGFORMS_FORM_REMOVE', $sf['title'])) ?></button>
            </div>
        </template>
        <?php endif; ?>
        <div id="subFormList_<?= $sf['id'] ?>" class="sub-form-list">
            <?php if ($isEdit && !empty($this->existingSubFormEntries[$sf['id']])) : ?>
                <?php foreach ($this->existingSubFormEntries[$sf['id']] as $idx => $entry) :
                    $entryPrefix = 'sf' . $sf['id'] . '_' . ($idx + 1);
                ?>
                    <div class="sub-form-entry" id="<?= $entryPrefix ?>"
                         data-form-definition-id="<?= $sf['id'] ?>"
                         data-entity-type="<?= $this->escape($sf['relationshipType']) ?>">
                        <h2 class="subFormTitle"><?= $this->escape($sf['title']) ?> <?= $idx + 1 ?></h2>
                        <?= renderQuestions($entry['questions'], $entryPrefix) ?>
                        <?php if (!$isLocked) : ?>
                        <button class="deleteStudentButton deleteBtn" type="button"><?= $this->escape(Text::sprintf('COM_REGFORMS_FORM_REMOVE', $sf['title'])) ?></button>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </fieldset>

    <?php if ($isLive && $this->captchaHtml !== '') : ?>
        <div id="regformsCaptchaContainer" class="question regforms-captcha"><?= $this->captchaHtml ?></div>
    <?php endif; ?>
</form>

<div class="formActions">
    <?php if (!$isLocked) : ?>
        <?php foreach ($subForms as $sf) : ?>
            <button id="addSubFormBtn_<?= $sf['id'] ?>" type="button" disabled>
                <?= $this->escape(Text::sprintf('COM_REGFORMS_FORM_ADD', $sf['title'])) ?>
            </button>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($isEdit) : ?>
        <?php if ($isLive) : ?>
            <button id="cancelBtn" type="button" class="cancelBtn"><?= Text::_('COM_REGFORMS_FORM_CANCEL') ?></button>
        <?php else : ?>
            <button id="backBtn" type="button" class="cancelBtn"><?= Text::_('COM_REGFORMS_FORM_BACK') ?></button>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($isLive) : ?>
        <button id="submitBtn" type="button" onclick="validateSubmission(event)" <?= !empty($subForms) ? 'disabled' : '' ?>>
            <?= Text::_($isEdit ? 'COM_REGFORMS_FORM_SAVE_CHANGES' : 'COM_REGFORMS_SUBMIT') ?>
        </button>
    <?php endif; ?>
</div>

<script>
    window.RegFormsConfig = <?= json_encode($jsConfig, $jsonFlags) ?>;
</script>
<?php endif; ?>
</div>
