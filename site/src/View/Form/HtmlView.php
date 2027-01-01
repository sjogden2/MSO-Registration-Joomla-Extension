<?php

namespace Joomla\Component\Regforms\Site\View\Form;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Exception\RouteNotFoundException;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ScriptText;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;

class HtmlView extends BaseHtmlView
{
    public $tournament;
    public $formDefinitions;
    public $formDefinitionId;
    public $fkValue;
    public $submissionUuid;
    public $isEdit;
    public $isSummary;
    public $summaryData;
    public $returnTo;
    public $primaryFormData;
    public $subFormStructures;
    public $existingSubFormEntries;
    /** Block schedules for the live block-clash check (N8, FormModel::getBlockClashPage()). */
    public array $blockClash = [];

    /** TournamentStatus::MODE_* — live, test (draft, managers), locked (closed) or manager (closed, managers). */
    public $displayMode = TournamentStatus::MODE_LIVE;
    /** Whether this visitor's submit / edit / delete requests are accepted (summary buttons). */
    public $canWrite = false;
    /** Session CSRF token for test mode: manager writes to a draft must carry it ('' otherwise). */
    public $csrfToken = '';
    /** Rendered captcha widget for new registrations ('' when no captcha is configured). */
    public $captchaHtml = '';
    /** When set, the form cannot be offered at all (e.g. misconfigured captcha): only this notice is shown. */
    public $unavailableMessage = '';

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $input = $app->getInput();

        $tournamentSlug = $input->getCmd('slug', '');
        $tournamentId = $input->getInt('tournament_id', 0);
        $this->fkValue = $input->getString('linked_to', '') ?: $input->getString('fk', '');
        $this->returnTo = $input->getString('return_to', '');
        if (!SubmissionValidator::isUuid($this->returnTo)) {
            $this->returnTo = '';
        }

        // Determine mode: summary (?edit=UUID) vs edit (?edit_form=UUID) vs new submission
        $summaryUuid = $input->getString('edit', '');
        $editFormUuid = $input->getString('edit_form', '');

        $this->isSummary = !empty($summaryUuid);
        $this->submissionUuid = $editFormUuid ?: '';
        $this->isEdit = !empty($this->submissionUuid);

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel();

        // Resolve tournament; its status decides who may see it (TournamentStatus)
        $this->tournament = $model->getTournament($tournamentSlug ?: $tournamentId);
        $isManager = (bool) $app->getIdentity()->authorise('core.manage', 'com_regforms');
        if (!$this->tournament || !TournamentStatus::isPublic($this->tournament->status, $isManager)) {
            throw new RouteNotFoundException(Text::_('COM_REGFORMS_NOTFOUND_TOURNAMENT'));
        }
        $this->displayMode = TournamentStatus::displayMode($this->tournament->status, $isManager);
        $this->canWrite = TournamentStatus::acceptsWrites($this->tournament->status, $isManager);
        if (TournamentStatus::needsSessionToken($this->displayMode)) {
            $this->csrfToken = Session::getFormToken();
        }

        // Summary mode — show submission overview
        if ($this->isSummary) {
            if (!SubmissionValidator::isUuid($summaryUuid)) {
                throw new RouteNotFoundException(Text::_('COM_REGFORMS_NOTFOUND_ENTRY'));
            }
            $this->summaryData = $model->getSummaryData($this->tournament->id, $summaryUuid);
            if (empty($this->summaryData)) {
                throw new RouteNotFoundException(Text::_('COM_REGFORMS_NOTFOUND_ENTRY'));
            }

            $app->getDocument()->setTitle(Text::sprintf('COM_REGFORMS_SUMMARY_PAGE_TITLE', $this->tournament->title));

            /** @var \Joomla\CMS\WebAsset\WebAssetManager $wa */
            $wa = $app->getDocument()->getWebAssetManager();
            $wa->useStyle('com_regforms.form');
            $wa->useStyle('com_regforms.summary');
            $wa->useScript('com_regforms.dialogs');
            $wa->useScript('com_regforms.fetch-utils');
            ScriptText::register('dialogs', 'summary');

            parent::display('summary');
            return;
        }

        // Get form definitions
        $this->formDefinitions = $model->getFormDefinitions($this->tournament->id);

        // Determine which form definition to show
        if ($this->isEdit) {
            // Editing — the submission must belong to this tournament. The parent UUID is
            // deliberately not exposed: a link to a child entry must not reveal its ancestors.
            $submission = $model->getSubmissionByUuid($this->submissionUuid);
            if (!$submission || (int) $submission->tournament_id !== (int) $this->tournament->id) {
                throw new RouteNotFoundException(Text::_('COM_REGFORMS_NOTFOUND_ENTRY'));
            }
            $this->formDefinitionId = (int) $submission->form_definition_id;
            $this->fkValue = '';
        } elseif (!empty($this->fkValue)) {
            // Linked form or added sub-form entry — form must be a child of the parent's form
            $this->formDefinitionId = $input->getInt('form', 0);
            $parent = $model->getSubmissionByUuid($this->fkValue);
            $childDef = null;
            foreach ($this->formDefinitions as $def) {
                if ((int) $def->id === $this->formDefinitionId) {
                    $childDef = $def;
                    break;
                }
            }

            if (!$parent || (int) $parent->tournament_id !== (int) $this->tournament->id
                || !$childDef || $childDef->relationship_type === 'division'
                || (int) $childDef->parent_form_id !== (int) $parent->form_definition_id) {
                throw new RouteNotFoundException(Text::_('COM_REGFORMS_NOTFOUND_FORM'));
            }

            // A linked form that has already been submitted redirects to its summary page
            if ($childDef->relationship_type === 'linked') {
                $existingUuid = $model->getExistingLinkedSubmissionUuid($this->fkValue, $this->formDefinitionId);
                if ($existingUuid) {
                    $slug = $this->tournament->slug;
                    $summaryUrl = \Joomla\CMS\Uri\Uri::root(true)
                        . '/index.php?option=com_regforms&slug=' . urlencode($slug)
                        . '&edit=' . urlencode($existingUuid);
                    $app->redirect($summaryUrl);
                    return;
                }
            }
        } else {
            // Default — show the division
            $divisionDef = $model->getDivisionFormDefinition($this->tournament->id);
            $this->formDefinitionId = $divisionDef ? (int) $divisionDef->id : 0;
            if (!$divisionDef) {
                throw new RouteNotFoundException(Text::_('COM_REGFORMS_NOTFOUND_FORM'));
            }

            if ($this->canWrite) {
                try {
                    $captcha = $model->getCaptcha();
                    $this->captchaHtml = $captcha ? (string) $captcha->display('regforms_captcha', 'regformsCaptcha', '') : '';
                } catch (ValidationException $e) {
                    // Misconfigured captcha: show the notice instead of a form that cannot be submitted
                    $this->unavailableMessage = $e->getMessage();
                }
            }
        }

        // Fetch form structures server-side for injection into JS config
        $this->primaryFormData = $model->getFormStructure(
            $this->formDefinitionId,
            $this->fkValue ?: null,
            $this->isEdit ? $this->submissionUuid : null
        );

        // Fetch sub-form structures (blank templates) — only for new submissions,
        // not when editing an individual form via ?edit_form=
        $this->subFormStructures = [];
        $this->existingSubFormEntries = [];
        if (!$this->isEdit) {
            $childDefs = $model->getChildFormDefinitions($this->formDefinitionId);
            foreach ($childDefs as $child) {
                if ($child->relationship_type === 'sub_form') {
                    // The page's main section is the sub-form's parent: its answers drive the show rules live
                    $this->subFormStructures[$child->id] = $model->getFormStructure((int) $child->id, null, null, true, $this->fkValue ?: null);
                }
            }
        }

        // Block-event clashes on the events question (N8), checked live on pages that can submit
        if ($this->canWrite) {
            $this->blockClash = $model->getBlockClashPage((int) $this->tournament->id, array_merge([$this->formDefinitionId], array_keys($this->subFormStructures)),
                $this->fkValue ?: null, $this->isEdit ? $this->submissionUuid : null);
        }

        // Set page title
        $app->getDocument()->setTitle($this->tournament->title);

        // Load CSS and JS
        /** @var \Joomla\CMS\WebAsset\WebAssetManager $wa */
        $wa = $app->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.form');
        if ($this->unavailableMessage !== '') {
            parent::display($tpl);
            return;
        }
        $wa->useScript('com_regforms.form-app');
        ScriptText::register('dialogs', 'validation', 'team-list', 'block-clash', 'multi-column', 'form-app');

        // Load schedule script if this form has SCHEDULE fields
        $hasScheduleFields = false;
        foreach ($this->primaryFormData['questions'] ?? [] as $q) {
            if (($q['type'] ?? '') === 'SCHEDULE') {
                $hasScheduleFields = true;
                break;
            }
        }
        if ($hasScheduleFields) {
            $wa->useStyle('com_regforms.schedule-timeline');
            $wa->useScript('com_regforms.schedule-timeline');
            ScriptText::register('pair-rule', 'schedule-timeline');
        }

        parent::display($tpl);
    }
}
