<?php

namespace Joomla\Component\Regforms\Site\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Regforms\Site\Service\EmailService;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;

class FormModel extends BaseDatabaseModel
{
    private ?EmailService $emailService = null;
    private ?ScheduleValidator $scheduleValidator = null;
    private array $cache = [];

    private function getEmailService(): EmailService
    {
        if (!$this->emailService) {
            $this->emailService = new EmailService($this->getDatabase());
        }
        return $this->emailService;
    }

    private function getScheduleValidator(): ScheduleValidator
    {
        if (!$this->scheduleValidator) {
            $this->scheduleValidator = new ScheduleValidator($this->getDatabase());
        }
        return $this->scheduleValidator;
    }

    /**
     * Get the tournament by slug or ID.
     */
    public function getTournament(string|int $slugOrId): ?object
    {
        $cacheKey = 'tournament_' . $slugOrId;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_tournaments'));

        if (is_numeric($slugOrId)) {
            $query->where($db->quoteName('id') . ' = ' . (int) $slugOrId);
        } else {
            $query->where($db->quoteName('slug') . ' = ' . $db->quote($slugOrId));
        }

        $result = $db->setQuery($query)->loadObject();
        $this->cache[$cacheKey] = $result;
        return $result;
    }

    /**
     * Get form definitions for a tournament.
     */
    public function getFormDefinitions(int $tournamentId): array
    {
        $cacheKey = 'formdefs_' . $tournamentId;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->order($db->quoteName('sort_order') . ' ASC');

        $result = $db->setQuery($query)->loadObjectList() ?: [];
        $this->cache[$cacheKey] = $result;
        return $result;
    }

    /**
     * Get the root form definition for a tournament.
     */
    public function getRootFormDefinition(int $tournamentId): ?object
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->where($db->quoteName('relationship_type') . ' = ' . $db->quote('root'))
            ->order($db->quoteName('sort_order') . ' ASC')
            ->setLimit(1);

        return $db->setQuery($query)->loadObject();
    }

    /**
     * Get child form definitions (sub_form and linked) for a parent form.
     */
    public function getChildFormDefinitions(int $parentFormDefId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('parent_form_id') . ' = ' . (int) $parentFormDefId)
            ->order($db->quoteName('sort_order') . ' ASC');

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Get a form definition by ID.
     */
    public function getFormDefinitionById(int $formDefId): ?object
    {
        $cacheKey = 'formdef_' . $formDefId;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('id') . ' = ' . (int) $formDefId);

        $result = $db->setQuery($query)->loadObject();
        $this->cache[$cacheKey] = $result;
        return $result;
    }

    /**
     * Count how many times each option has been selected across all submissions for a field.
     */
    public function getOptionUsageCounts(int $fieldId, string $fieldType): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('value'))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('field_id') . ' = ' . (int) $fieldId)
            ->where($db->quoteName('value') . ' != ' . $db->quote(''));
        $values = $db->setQuery($query)->loadColumn();

        $counts = [];
        foreach ($values as $value) {
            if ($fieldType === 'CHECKBOX') {
                // Checkbox values are pipe-delimited
                $selected = array_map('trim', explode('|', $value));
            } else {
                $selected = [$value];
            }
            foreach ($selected as $opt) {
                $opt = trim($opt);
                if ($opt !== '') {
                    $counts[$opt] = ($counts[$opt] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * Validate that selected options haven't exceeded their capacity limits.
     * Throws RuntimeException if any option is over capacity.
     */
    private function validateOptionLimits($db, array $fields): void
    {
        foreach ($fields as $field) {
            $fieldId = (int) ($field['fieldId'] ?? 0);
            if (!$fieldId || empty($field['answer'])) continue;

            // Load field definition to check for option limits
            $query = $db->getQuery(true)
                ->select([$db->quoteName('field_type'), $db->quoteName('field_config')])
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('id') . ' = ' . $fieldId);
            $fieldDef = $db->setQuery($query)->loadObject();
            if (!$fieldDef) continue;

            $config = $fieldDef->field_config ? json_decode($fieldDef->field_config, true) : [];
            if (empty($config['optionLimits'])) continue;

            $limits = $config['optionLimits'];
            $counts = $this->getOptionUsageCounts($fieldId, $fieldDef->field_type);

            // Parse selected options from the answer
            $answer = $field['answer'];
            if ($fieldDef->field_type === 'CHECKBOX') {
                $selected = array_map('trim', explode('|', $answer));
            } else {
                $selected = [trim($answer)];
            }

            foreach ($selected as $opt) {
                if ($opt === '') continue;
                if (isset($limits[$opt]) && $limits[$opt] > 0) {
                    $currentCount = $counts[$opt] ?? 0;
                    if ($currentCount >= $limits[$opt]) {
                        throw new \RuntimeException(
                            'The option "' . $opt . '" has reached its capacity limit and can no longer be selected.'
                        );
                    }
                }
            }
        }
    }

    /**
     * Build the form structure JSON for the frontend renderer.
     */
    public function getFormStructure(int $formDefId, ?string $fkValue = null, ?string $submissionUuid = null): array
    {
        $formDef = $this->getFormDefinitionById($formDefId);
        if (!$formDef) {
            return ['error' => 'Form definition not found.'];
        }

        // Pre-fill from existing submission if editing
        $existingData = null;
        if ($submissionUuid) {
            $existingData = $this->getSubmissionValuesMap($submissionUuid);
        }

        // For linked forms (new submissions only), fetch parent chain values for code-based auto-fill
        $parentCodeValues = [];
        if ($formDef->relationship_type === 'linked' && $fkValue && !$submissionUuid) {
            $parentCodeValues = $this->getParentChainValuesByCode($fkValue);
        }

        $db = $this->getDatabase();

        // Load fields
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDef->id)
            ->order($db->quoteName('sort_order') . ' ASC');
        $fields = $db->setQuery($query)->loadObjectList() ?: [];

        $questions = [];

        // Every section needs its own UUID
        $questions[] = [
            'type' => 'UUID',
            'title' => 'Submission UUID',
            'index' => 'uuid',
            'required' => true,
            'answer' => $submissionUuid,
        ];

        // Add FK field if this form has a parent (sub_form or linked)
        if (!empty($formDef->parent_form_id)) {
            $questions[] = [
                'type' => 'UUID-FK',
                'title' => 'Parent Submission',
                'index' => 'fk',
                'required' => true,
                'answer' => $fkValue,
            ];
        }

        // Timestamp for root and linked forms
        if (in_array($formDef->relationship_type, ['root', 'linked'])) {
            $questions[] = [
                'type' => 'TIMESTAMP',
                'title' => 'Timestamp',
                'index' => 'timestamp',
                'required' => true,
            ];
        }

        // User-defined fields
        foreach ($fields as $index => $field) {
            $q = [
                'type' => $field->field_type,
                'title' => $field->label,
                'helpText' => $field->help_text ?? '',
                'index' => $index,
                'required' => (bool) $field->required,
                'fieldId' => $field->id,
            ];

            // Pre-fill from existing submission (edit mode)
            if ($existingData && isset($existingData[$field->name])) {
                $q['answer'] = $existingData[$field->name];
            }

            // Auto-fill from parent chain for linked forms (code matching)
            if (!isset($q['answer']) && !empty($parentCodeValues) && isset($parentCodeValues[$field->name])) {
                $q['answer'] = $parentCodeValues[$field->name];
            }

            // Options
            $options = $field->options ? json_decode($field->options, true) : null;
            if (!empty($options)) {
                $q['options'] = $options;
            }

            // Type-specific config
            $config = $field->field_config ? json_decode($field->field_config, true) : [];
            foreach (['columns', 'rows', 'min', 'max', 'scaleLabelLow', 'scaleLabelHigh', 'mediaUrl'] as $prop) {
                if (isset($config[$prop])) {
                    $q[$prop] = $config[$prop];
                }
            }

            // Schedule fields pass their config for the frontend template
            if ($field->field_type === 'SCHEDULE') {
                $q['scheduleConfig'] = $config;
            }

            // Option limits and usage counts for choice fields
            if (!empty($config['optionLimits']) && !empty($options)) {
                $q['optionLimits'] = $config['optionLimits'];
                $q['optionCounts'] = $this->getOptionUsageCounts((int) $field->id, $field->field_type);
            }

            $questions[] = $q;
        }

        return [
            'formTitle' => $formDef->title,
            'formDescription' => $formDef->description ?? '',
            'formDefinitionId' => $formDef->id,
            'relationshipType' => $formDef->relationship_type,
            'maxInstances' => $formDef->max_instances,
            'questions' => $questions,
        ];
    }

    /**
     * Get existing child submissions for a parent submission, grouped by form definition ID.
     * Each entry is a pre-filled form structure from getFormStructure().
     *
     * @param string $parentUuid  The parent submission UUID
     * @return array  Keyed by form_definition_id => [ structure, structure, ... ]
     */
    public function getChildSubmissionStructures(string $parentUuid): array
    {
        $db = $this->getDatabase();

        // Resolve parent submission ID from UUID
        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('uuid') . ' = ' . $db->quote($parentUuid));
        $parentId = (int) $db->setQuery($query)->loadResult();

        if (!$parentId) {
            return [];
        }

        // Get child submissions
        $query = $db->getQuery(true)
            ->select('uuid, form_definition_id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('parent_submission_id') . ' = ' . $parentId)
            ->order($db->quoteName('created') . ' ASC');
        $children = $db->setQuery($query)->loadObjectList() ?: [];

        $result = [];
        foreach ($children as $child) {
            $structure = $this->getFormStructure(
                (int) $child->form_definition_id,
                $parentUuid,
                $child->uuid
            );
            $result[(int) $child->form_definition_id][] = $structure;
        }

        return $result;
    }

    /**
     * Submit form data — insert new submissions and values.
     *
     * @param array $data Payload: { tournament_id, sections: [{ form_definition_id, uuid, parent_uuid, fields: [{ fieldId, question, answer }] }] }
     * @return array Result with status and submission UUIDs
     */
    public function submitForm(array $data): array
    {
        $db = $this->getDatabase();
        $tournamentId = (int) ($data['tournament_id'] ?? 0);

        if (!$tournamentId) {
            throw new \RuntimeException('Missing tournament_id.');
        }

        // Verify tournament is open
        $tournament = $this->getTournament($tournamentId);
        if (!$tournament || $tournament->status !== 'open') {
            throw new \RuntimeException('Tournament is not currently accepting submissions.');
        }

        $sections = $data['sections'] ?? [];
        if (empty($sections)) {
            throw new \RuntimeException('No form sections provided.');
        }

        $createdSubmissions = [];
        // Map UUIDs to submission IDs for parent linking
        $uuidToId = [];

        $db->transactionStart();

        try {
            foreach ($sections as $section) {
                $formDefId = (int) ($section['form_definition_id'] ?? 0);
                $uuid = $section['uuid'] ?? '';
                $parentUuid = $section['parent_uuid'] ?? null;
                $fields = $section['fields'] ?? [];

                if (!$formDefId || !$uuid) {
                    throw new \RuntimeException('Missing form_definition_id or uuid in section.');
                }

                // Resolve parent submission ID
                $parentSubmissionId = null;
                if ($parentUuid && isset($uuidToId[$parentUuid])) {
                    $parentSubmissionId = $uuidToId[$parentUuid];
                } elseif ($parentUuid) {
                    // Look up existing parent submission by UUID
                    $query = $db->getQuery(true)
                        ->select('id')
                        ->from($db->quoteName('#__regforms_submissions'))
                        ->where($db->quoteName('uuid') . ' = ' . $db->quote($parentUuid));
                    $parentSubmissionId = $db->setQuery($query)->loadResult();
                }

                // Detect submitter email from email fields
                $submitterEmail = null;
                foreach ($fields as $field) {
                    if (!empty($field['isEmailField']) && !empty($field['answer'])) {
                        $submitterEmail = $field['answer'];
                        break;
                    }
                }

                // Validate option limits for choice fields
                $this->validateOptionLimits($db, $fields);

                // Validate schedule field selections
                $this->getScheduleValidator()->validateScheduleSelection($db, $fields, $formDefId, null, [$this, 'getFormDefinitionById']);

                // Insert submission header
                $submission = (object) [
                    'uuid' => $uuid,
                    'tournament_id' => $tournamentId,
                    'form_definition_id' => $formDefId,
                    'parent_submission_id' => $parentSubmissionId,
                    'status' => 'submitted',
                    'submitted_by_email' => $submitterEmail,
                    'created' => Factory::getDate()->toSql(),
                    'modified' => Factory::getDate()->toSql(),
                ];

                $db->insertObject('#__regforms_submissions', $submission);
                $submissionId = $db->insertid();
                $uuidToId[$uuid] = $submissionId;

                // Insert field values
                foreach ($fields as $field) {
                    $fieldId = (int) ($field['fieldId'] ?? 0);
                    if (!$fieldId) continue;

                    $value = $field['answer'] ?? '';
                    if (is_array($value)) {
                        $value = implode(' | ', $value);
                    }

                    $valueObj = (object) [
                        'submission_id' => $submissionId,
                        'field_id' => $fieldId,
                        'value' => $value,
                    ];

                    $db->insertObject('#__regforms_submission_values', $valueObj);
                }

                $createdSubmissions[] = [
                    'uuid' => $uuid,
                    'form_definition_id' => $formDefId,
                    'submission_id' => $submissionId,
                ];
            }

            $db->transactionCommit();
        } catch (\Exception $e) {
            $db->transactionRollback();
            throw $e;
        }

        // Send emails after successful commit
        $this->getEmailService()->sendSubmissionEmails($tournamentId, $createdSubmissions);

        return [
            'status' => 'OK',
            'submissions' => $createdSubmissions,
        ];
    }

    /**
     * Delete a submission and all its descendant submissions (children, grandchildren, etc.).
     * Submission values are cascade-deleted by the database.
     */
    public function deleteSubmission(string $uuid): void
    {
        $db = $this->getDatabase();

        // Look up the submission and verify the tournament is open
        $query = $db->getQuery(true)
            ->select('s.id, s.tournament_id, t.status AS tournament_status')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('s.tournament_id'))
            ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($uuid));
        $submission = $db->setQuery($query)->loadObject();

        if (!$submission) {
            throw new \RuntimeException('Submission not found.');
        }
        if ($submission->tournament_status !== 'open') {
            throw new \RuntimeException('Tournament is not currently accepting changes.');
        }

        // Collect all descendant submission IDs (parent_submission_id uses SET NULL,
        // so we must delete children explicitly before deleting the parent)
        $idsToDelete = [];
        $this->collectDescendantIds($db, (int) $submission->id, $idsToDelete);
        $idsToDelete[] = (int) $submission->id;

        $db->transactionStart();
        try {
            // Delete from deepest children first (reverse order)
            foreach (array_reverse($idsToDelete) as $id) {
                $query = $db->getQuery(true)
                    ->delete($db->quoteName('#__regforms_submissions'))
                    ->where($db->quoteName('id') . ' = ' . (int) $id);
                $db->setQuery($query)->execute();
            }
            $db->transactionCommit();
        } catch (\Exception $e) {
            $db->transactionRollback();
            throw $e;
        }
    }

    /**
     * Recursively collect all descendant submission IDs.
     */
    private function collectDescendantIds($db, int $parentId, array &$ids): void
    {
        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('parent_submission_id') . ' = ' . (int) $parentId);
        $childIds = $db->setQuery($query)->loadColumn();

        foreach ($childIds as $childId) {
            $ids[] = (int) $childId;
            $this->collectDescendantIds($db, (int) $childId, $ids);
        }
    }

    /**
     * Update an existing submission's field values.
     */
    public function updateSubmission(array $data): array
    {
        $db = $this->getDatabase();
        $uuid = $data['submission_uuid'];
        $fields = $data['fields'] ?? [];

        // Support sections-based payload (fields nested inside sections array)
        if (empty($fields) && !empty($data['sections'])) {
            foreach ($data['sections'] as $section) {
                $fields = array_merge($fields, $section['fields'] ?? []);
            }
        }

        // Find submission
        $query = $db->getQuery(true)
            ->select('s.*, t.status AS tournament_status')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('s.tournament_id'))
            ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($uuid));
        $submission = $db->setQuery($query)->loadObject();

        if (!$submission) {
            throw new \RuntimeException('Submission not found.');
        }

        if ($submission->tournament_status === 'closed') {
            throw new \RuntimeException('This tournament is no longer accepting edits.');
        }

        $db->transactionStart();

        try {
            // Validate schedule field selections (exclude current submission from counts)
            $this->getScheduleValidator()->validateScheduleSelection($db, $fields, (int) $submission->form_definition_id, (int) $submission->id, [$this, 'getFormDefinitionById']);

            // Upsert values
            foreach ($fields as $field) {
                $fieldId = (int) ($field['fieldId'] ?? 0);
                if (!$fieldId) continue;

                $value = $field['answer'] ?? '';
                if (is_array($value)) {
                    $value = implode(' | ', $value);
                }

                // Check if value exists
                $query = $db->getQuery(true)
                    ->select('id')
                    ->from($db->quoteName('#__regforms_submission_values'))
                    ->where($db->quoteName('submission_id') . ' = ' . (int) $submission->id)
                    ->where($db->quoteName('field_id') . ' = ' . $fieldId);
                $existingId = $db->setQuery($query)->loadResult();

                if ($existingId) {
                    $query = $db->getQuery(true)
                        ->update($db->quoteName('#__regforms_submission_values'))
                        ->set($db->quoteName('value') . ' = ' . $db->quote($value))
                        ->where($db->quoteName('id') . ' = ' . (int) $existingId);
                    $db->setQuery($query)->execute();
                } else {
                    $valueObj = (object) [
                        'submission_id' => $submission->id,
                        'field_id' => $fieldId,
                        'value' => $value,
                    ];
                    $db->insertObject('#__regforms_submission_values', $valueObj);
                }
            }

            // Update submission status and timestamp
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__regforms_submissions'))
                ->set($db->quoteName('status') . ' = ' . $db->quote('edited'))
                ->set($db->quoteName('modified') . ' = ' . $db->quote(Factory::getDate()->toSql()))
                ->where($db->quoteName('id') . ' = ' . (int) $submission->id);
            $db->setQuery($query)->execute();

            $db->transactionCommit();
        } catch (\Exception $e) {
            $db->transactionRollback();
            throw $e;
        }

        // Send edit-notification emails
        $this->getEmailService()->sendEditEmails($submission);

        return ['status' => 'OK', 'uuid' => $uuid];
    }

    /**
     * Get submission values as a field_name => value map.
     */
    public function getSubmissionValuesMap(string $uuid): array
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select('ff.name, ff.label, sv.value')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_submission_values', 'sv') . ' ON ' . $db->quoteName('sv.submission_id') . ' = ' . $db->quoteName('s.id'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('sv.field_id'))
            ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($uuid));

        $rows = $db->setQuery($query)->loadObjectList() ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[$row->name] = $row->value;
            $map[$row->label] = $row->value; // Allow lookup by label too
        }

        return $map;
    }

    /**
     * Get all field values from a submission and its ancestors, keyed by field code (name).
     * Child values take priority over parent values when codes collide.
     */
    public function getParentChainValuesByCode(string $uuid): array
    {
        $db = $this->getDatabase();

        // Resolve the submission
        $query = $db->getQuery(true)
            ->select('id, parent_submission_id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('uuid') . ' = ' . $db->quote($uuid));
        $submission = $db->setQuery($query)->loadObject();

        if (!$submission) {
            return [];
        }

        // Walk up the parent chain collecting values keyed by field code
        $allValues = [];
        $currentId = (int) $submission->id;

        while ($currentId) {
            $query = $db->getQuery(true)
                ->select('ff.name, sv.value')
                ->from($db->quoteName('#__regforms_submission_values', 'sv'))
                ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('sv.field_id'))
                ->where($db->quoteName('sv.submission_id') . ' = ' . $currentId);
            $rows = $db->setQuery($query)->loadObjectList() ?: [];

            foreach ($rows as $row) {
                // Child values take priority — don't overwrite
                if (!isset($allValues[$row->name])) {
                    $allValues[$row->name] = $row->value;
                }
            }

            // Move to parent
            $query = $db->getQuery(true)
                ->select('parent_submission_id')
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . $currentId);
            $parentId = $db->setQuery($query)->loadResult();
            $currentId = $parentId ? (int) $parentId : 0;
        }

        return $allValues;
    }

    /**
     * Get roster data: root submission + all child submissions recursively.
     */
    public function getRosterData(int $tournamentId, string $rootUuid): array
    {
        $db = $this->getDatabase();

        // Load root submission
        $query = $db->getQuery(true)
            ->select('s.*, fd.title AS form_title, fd.relationship_type')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($rootUuid))
            ->where($db->quoteName('s.tournament_id') . ' = ' . (int) $tournamentId);
        $rootSub = $db->setQuery($query)->loadObject();

        if (!$rootSub) {
            return [];
        }

        return $this->buildRosterNode($rootSub);
    }

    /**
     * Recursively build a roster node with children.
     */
    private function buildRosterNode(object $submission): array
    {
        $db = $this->getDatabase();
        $values = $this->getSubmissionValuesMapById($submission->id);

        $node = [
            'uuid' => $submission->uuid,
            'formTitle' => $submission->form_title ?? '',
            'relationshipType' => $submission->relationship_type ?? 'root',
            'values' => $values,
            'created' => $submission->created,
            'children' => [],
        ];

        // Get child submissions
        $query = $db->getQuery(true)
            ->select('s.*, fd.title AS form_title, fd.relationship_type')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.parent_submission_id') . ' = ' . (int) $submission->id)
            ->order($db->quoteName('s.created') . ' ASC');
        $childSubs = $db->setQuery($query)->loadObjectList() ?: [];

        foreach ($childSubs as $child) {
            $node['children'][] = $this->buildRosterNode($child);
        }

        return $node;
    }

    /**
     * Build summary data for a submission and all its descendants.
     * Used by the submission summary page (edit link).
     */
    public function getSummaryData(int $tournamentId, string $submissionUuid): array
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select('s.*, fd.title AS form_title, fd.relationship_type, fd.id AS form_def_id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($submissionUuid))
            ->where($db->quoteName('s.tournament_id') . ' = ' . (int) $tournamentId);
        $submission = $db->setQuery($query)->loadObject();

        if (!$submission) {
            return [];
        }

        return $this->buildSummaryNode($submission);
    }

    /**
     * Recursively build a summary node with fields, sub-form groups, and linked form status.
     */
    private function buildSummaryNode(object $submission): array
    {
        $db = $this->getDatabase();

        $fields = $this->getSubmissionFieldsWithLabels((int) $submission->id);
        $childDefs = $this->getChildFormDefinitions((int) $submission->form_def_id);

        $subFormGroups = [];
        $linkedForms = [];

        foreach ($childDefs as $childDef) {
            if ($childDef->relationship_type === 'sub_form') {
                $childSubs = $this->getChildSubmissionsByFormDef((int) $submission->id, (int) $childDef->id);
                $entries = [];
                foreach ($childSubs as $childSub) {
                    $entries[] = $this->buildSummaryNode($childSub);
                }
                $subFormGroups[] = [
                    'formTitle' => $childDef->title,
                    'formDefinitionId' => (int) $childDef->id,
                    'entries' => $entries,
                ];
            } elseif ($childDef->relationship_type === 'linked') {
                $linkedSub = $this->getLinkedSubmission((int) $submission->id, (int) $childDef->id);
                $linkedForms[] = [
                    'formTitle' => $childDef->title,
                    'formDefinitionId' => (int) $childDef->id,
                    'submitted' => $linkedSub !== null,
                    'submissionUuid' => $linkedSub ? $linkedSub->uuid : null,
                    'status' => $linkedSub ? $linkedSub->status : null,
                ];
            }
        }

        return [
            'uuid' => $submission->uuid,
            'formTitle' => $submission->form_title,
            'formDefinitionId' => (int) $submission->form_def_id,
            'relationshipType' => $submission->relationship_type,
            'status' => $submission->status,
            'fields' => $fields,
            'subFormGroups' => $subFormGroups,
            'linkedForms' => $linkedForms,
        ];
    }

    /**
     * Get submission field values with labels, excluding display-only fields.
     */
    private function getSubmissionFieldsWithLabels(int $submissionId): array
    {
        $db = $this->getDatabase();
        $excludeTypes = ['SECTION_HEADER', 'PAGE_BREAK', 'IMAGE', 'VIDEO'];
        $query = $db->getQuery(true)
            ->select('ff.label, ff.field_type, sv.value')
            ->from($db->quoteName('#__regforms_submission_values', 'sv'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('sv.field_id'))
            ->where($db->quoteName('sv.submission_id') . ' = ' . (int) $submissionId)
            ->where($db->quoteName('ff.field_type') . ' NOT IN (' . implode(',', array_map([$db, 'quote'], $excludeTypes)) . ')')
            ->order($db->quoteName('ff.sort_order') . ' ASC');

        $rows = $db->setQuery($query)->loadObjectList() ?: [];
        $fields = [];
        foreach ($rows as $row) {
            $fields[] = ['label' => $row->label, 'value' => $row->value];
        }
        return $fields;
    }

    /**
     * Get child submissions for a specific parent and form definition.
     */
    private function getChildSubmissionsByFormDef(int $parentSubmissionId, int $formDefId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('s.*, fd.title AS form_title, fd.relationship_type, fd.id AS form_def_id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.parent_submission_id') . ' = ' . (int) $parentSubmissionId)
            ->where($db->quoteName('s.form_definition_id') . ' = ' . (int) $formDefId)
            ->order($db->quoteName('s.created') . ' ASC');

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Get the linked form submission for a parent submission and form definition (if any).
     */
    private function getLinkedSubmission(int $parentSubmissionId, int $formDefId): ?object
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('parent_submission_id') . ' = ' . (int) $parentSubmissionId)
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDefId)
            ->order($db->quoteName('created') . ' DESC')
            ->setLimit(1);

        return $db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * Check if a linked form submission exists for a parent UUID and form definition.
     * Returns the existing submission UUID if found, null otherwise.
     */
    public function getExistingLinkedSubmissionUuid(string $parentUuid, int $formDefId): ?string
    {
        $db = $this->getDatabase();

        // Resolve parent UUID to ID
        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('uuid') . ' = ' . $db->quote($parentUuid));
        $parentId = (int) $db->setQuery($query)->loadResult();

        if (!$parentId) {
            return null;
        }

        $existing = $this->getLinkedSubmission($parentId, $formDefId);

        return $existing ? $existing->uuid : null;
    }

    /**
     * Resend on_submit emails for a submission.
     */
    public function resendSubmissionEmail(string $submissionUuid): void
    {
        $this->getEmailService()->resendSubmissionEmail($submissionUuid);
    }


    /**
     * Get submission values by internal submission ID.
     */
    private function getSubmissionValuesMapById(int $submissionId): array
    {
        $db = $this->getDatabase();

        // Get the form definition code for this submission
        $query = $db->getQuery(true)
            ->select('fd.code')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.id') . ' = ' . (int) $submissionId);
        $formCode = $db->setQuery($query)->loadResult();

        $query = $db->getQuery(true)
            ->select('ff.name, ff.label, sv.value')
            ->from($db->quoteName('#__regforms_submission_values', 'sv'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('sv.field_id'))
            ->where($db->quoteName('sv.submission_id') . ' = ' . (int) $submissionId);

        $rows = $db->setQuery($query)->loadObjectList() ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[$row->name] = $row->value;
            // Also add form-code-prefixed key for explicit parent references
            if ($formCode) {
                $map[$formCode . ':' . $row->name] = $row->value;
            }
        }

        return $map;
    }

    /**
     * Get the full schedule context needed by the frontend to render a SCHEDULE field.
     */
    public function getScheduleContext(int $fieldId, string $parentSubmissionUuid, ?string $editSubmissionUuid = null): array
    {
        return $this->getScheduleValidator()->getScheduleContext($fieldId, $parentSubmissionUuid, $editSubmissionUuid, [$this, 'getFormDefinitionById']);
    }

    /**
     * Count how many submissions have selected each timeslot for a given SCHEDULE field.
     */
    public function getScheduleSlotUsageCounts(int $fieldId, ?int $excludeSubmissionId = null): array
    {
        return $this->getScheduleValidator()->getScheduleSlotUsageCounts($fieldId, $excludeSubmissionId);
    }
}
