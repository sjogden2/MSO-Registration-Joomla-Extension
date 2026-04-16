<?php

namespace Joomla\Component\Regforms\Site\View\Form;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Exception\RouteNotFoundException;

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

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $input = $app->getInput();

        $tournamentSlug = $input->getCmd('slug', '');
        $tournamentId = $input->getInt('tournament_id', 0);
        $this->fkValue = $input->getString('linked_to', '') ?: $input->getString('fk', '');
        $this->returnTo = $input->getString('return_to', '');

        // Determine mode: summary (?edit=UUID) vs edit (?edit_form=UUID) vs new submission
        $summaryUuid = $input->getString('edit', '');
        $editFormUuid = $input->getString('edit_form', '');

        $this->isSummary = !empty($summaryUuid);
        $this->submissionUuid = $editFormUuid ?: '';
        $this->isEdit = !empty($this->submissionUuid);

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel();

        // Resolve tournament
        $this->tournament = $model->getTournament($tournamentSlug ?: $tournamentId);
        if (!$this->tournament) {
            throw new RouteNotFoundException('Tournament not found.');
        }

        // Summary mode — show submission overview
        if ($this->isSummary) {
            $this->summaryData = $model->getSummaryData($this->tournament->id, $summaryUuid);
            if (empty($this->summaryData)) {
                throw new RouteNotFoundException('Submission not found.');
            }

            $app->getDocument()->setTitle($this->tournament->title . ' - Submission Summary');

            /** @var \Joomla\CMS\WebAsset\WebAssetManager $wa */
            $wa = $app->getDocument()->getWebAssetManager();
            $wa->useStyle('com_regforms.form');
            $wa->useStyle('com_regforms.roster');
            $wa->useScript('com_regforms.dialogs');

            parent::display('summary');
            return;
        }

        // Get form definitions
        $this->formDefinitions = $model->getFormDefinitions($this->tournament->id);

        // Determine which form definition to show
        if ($this->isEdit) {
            // Editing — resolve form_definition_id and parent UUID from the submission
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select(['s.form_definition_id', 'ps.uuid AS parent_uuid'])
                ->from($db->quoteName('#__regforms_submissions', 's'))
                ->leftJoin(
                    $db->quoteName('#__regforms_submissions', 'ps')
                    . ' ON ' . $db->quoteName('ps.id') . ' = ' . $db->quoteName('s.parent_submission_id')
                )
                ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($this->submissionUuid));
            $row = $db->setQuery($query)->loadObject();
            $this->formDefinitionId = (int) ($row->form_definition_id ?? 0);

            // Populate fkValue from parent submission so schedule fields can load
            if (empty($this->fkValue) && !empty($row->parent_uuid)) {
                $this->fkValue = $row->parent_uuid;
            }
        } elseif (!empty($this->fkValue)) {
            // Linked form — form_definition_id must be specified
            $this->formDefinitionId = $input->getInt('form', 0);
            if (!$this->formDefinitionId) {
                throw new \RuntimeException('Missing form parameter for linked form.', 400);
            }

            // If this is a linked form that has already been submitted, redirect to its summary page
            $isLinkedForm = false;
            foreach ($this->formDefinitions as $def) {
                if ((int) $def->id === $this->formDefinitionId && $def->relationship_type === 'linked') {
                    $isLinkedForm = true;
                    break;
                }
            }
            if ($isLinkedForm) {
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
            // Default — show root form
            $rootDef = $model->getRootFormDefinition($this->tournament->id);
            $this->formDefinitionId = $rootDef ? (int) $rootDef->id : 0;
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
                    $this->subFormStructures[$child->id] = $model->getFormStructure((int) $child->id);
                }
            }
        }

        // Set page title
        $app->getDocument()->setTitle($this->tournament->title);

        // Load CSS and JS
        /** @var \Joomla\CMS\WebAsset\WebAssetManager $wa */
        $wa = $app->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.form');
        $wa->useScript('com_regforms.form-app');

        // Load schedule script if this form has SCHEDULE fields
        $hasScheduleFields = false;
        foreach ($this->primaryFormData['questions'] ?? [] as $q) {
            if (($q['type'] ?? '') === 'SCHEDULE') {
                $hasScheduleFields = true;
                break;
            }
        }
        if ($hasScheduleFields) {
            // Mobiscroll Timeline version (original: com_regforms.schedule)
            $wa->useStyle('com_regforms.schedule-mobiscroll');
            $wa->useScript('com_regforms.schedule-mobiscroll');
        }

        parent::display($tpl);
    }
}
