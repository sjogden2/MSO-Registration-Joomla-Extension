<?php

namespace Joomla\Component\Regforms\Site\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Captcha\Captcha;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\EmailService;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;

class FormModel extends BaseDatabaseModel
{
    private ?EmailService $emailService = null;
    private ?ScheduleValidator $scheduleValidator = null;
    private ?SubmissionValidator $submissionValidator = null;
    private array $cache = [];

    /** Upper bounds on a single public request. */
    private const MAX_SECTIONS = 100;
    private const MAX_FIELDS_PER_SECTION = 500;

    private function getEmailService(): EmailService
    {
        if (!$this->emailService) {
            $this->emailService = new EmailService($this->getDatabase());
        }
        return $this->emailService;
    }

    private function getSubmissionValidator(): SubmissionValidator
    {
        if (!$this->submissionValidator) {
            $this->submissionValidator = new SubmissionValidator($this->getDatabase());
        }
        return $this->submissionValidator;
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

        // Only an int (or a digits-only string) is an ID; anything else is a slug (e.g. "2.0", "1e3")
        if (is_int($slugOrId) || ctype_digit($slugOrId)) {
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
    public function getOptionUsageCounts(int $fieldId, string $fieldType, ?int $excludeSubmissionId = null): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('value'))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('field_id') . ' = ' . (int) $fieldId)
            ->where($db->quoteName('value') . ' != ' . $db->quote(''));
        if ($excludeSubmissionId) {
            $query->where($db->quoteName('submission_id') . ' != ' . (int) $excludeSubmissionId);
        }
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
     * Reject selections of options that have reached their capacity limit.
     *
     * On edit only newly added options are checked: an option the submission already holds stays
     * valid even if its limit has since been lowered or overfilled.
     *
     * @param array    $values              fieldId => normalised value
     * @param array    $fieldDefs           fieldId => field definition (from SubmissionValidator::getFields)
     * @param int|null $excludeSubmissionId Submission being edited (its current answer is not counted)
     * @param array    $previousValues      fieldId => value currently stored for the edited submission
     */
    private function validateOptionLimits(array $values, array $fieldDefs, ?int $excludeSubmissionId = null, array $previousValues = []): void
    {
        foreach ($values as $fieldId => $answer) {
            $fieldDef = $fieldDefs[$fieldId] ?? null;
            $limits = $fieldDef->config['optionLimits'] ?? [];
            // Limits apply to choice fields; a RANK answer always contains every option
            if (!$fieldDef || empty($limits) || trim($answer) === ''
                || !in_array($fieldDef->field_type, ['MULTIPLE_CHOICE', 'CHECKBOX', 'LIST', 'DROPDOWN'], true)) {
                continue;
            }

            $counts = $this->getOptionUsageCounts((int) $fieldId, $fieldDef->field_type, $excludeSubmissionId);
            $split = fn (string $v) => $fieldDef->field_type === 'CHECKBOX' ? array_map('trim', explode('|', $v)) : [trim($v)];
            $alreadyHeld = $split((string) ($previousValues[$fieldId] ?? ''));

            foreach ($split($answer) as $opt) {
                if ($opt === '' || in_array($opt, $alreadyHeld, true)) continue;
                if (isset($limits[$opt]) && (int) $limits[$opt] > 0 && ($counts[$opt] ?? 0) >= (int) $limits[$opt]) {
                    throw new ValidationException(
                        'The option "' . $opt . '" has reached its capacity limit and can no longer be selected.'
                    );
                }
            }
        }
    }

    /**
     * Run $fn while holding a per-tournament named lock, so capacity checks and the inserts that
     * depend on them cannot interleave between concurrent requests. The lock is taken before the
     * transaction starts, so the transaction's reads see every previously committed submission.
     */
    private function withTournamentLock(int $tournamentId, callable $fn): mixed
    {
        $db = $this->getDatabase();
        $lockName = $db->quote(substr('regforms_' . $db->getPrefix() . 't' . $tournamentId, 0, 64));

        if ((int) $db->setQuery('SELECT GET_LOCK(' . $lockName . ', 15)')->loadResult() !== 1) {
            throw new ValidationException('The registration system is busy. Please try again in a moment.');
        }

        try {
            return $fn();
        } finally {
            try {
                $db->setQuery('SELECT RELEASE_LOCK(' . $lockName . ')')->execute();
            } catch (\Throwable $e) {
                // Never mask the original exception; the lock is released with the connection anyway
                ErrorLog::error('RELEASE_LOCK failed for ' . $lockName, $e);
            }
        }
    }

    /**
     * The captcha plugin configured for new registrations ('' when none):
     * component option, falling back to Global Configuration → Default Captcha.
     */
    public function getCaptchaPlugin(): string
    {
        $plugin = (string) ComponentHelper::getParams('com_regforms')->get('captcha', '');
        if ($plugin === '') {
            $plugin = (string) Factory::getApplication()->get('captcha', '0');
        }

        return $plugin === '0' ? '' : $plugin;
    }

    /**
     * The Captcha object for new registrations, or null when no captcha is configured.
     * A configured but missing/disabled plugin is a misconfiguration: logged and refused loudly.
     */
    public function getCaptcha(): ?Captcha
    {
        $plugin = $this->getCaptchaPlugin();
        if ($plugin === '') {
            return null;
        }

        try {
            if (!PluginHelper::isEnabled('captcha', $plugin)) {
                throw new \RuntimeException('Captcha plugin is not installed or not enabled');
            }
            $captcha = Captcha::getInstance($plugin, ['namespace' => 'com_regforms']);
        } catch (\RuntimeException $e) {
            $ref = ErrorLog::error('Captcha plugin "' . $plugin . '" could not be loaded', $e);
            throw new ValidationException('Registration is temporarily unavailable. Please contact the organisers (reference ' . $ref . ').');
        }

        return $captcha;
    }

    private function verifyCaptcha(mixed $response): void
    {
        $captcha = $this->getCaptcha();
        if ($captcha === null) {
            return;
        }

        try {
            $ok = $captcha && $captcha->checkAnswer(is_string($response) ? $response : '');
        } catch (\RuntimeException $e) {
            // Plugins throw for a missing/garbled answer
            $ok = false;
        }

        if (!$ok) {
            throw new ValidationException('Please complete the CAPTCHA check and try again.');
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

        // Edited submission's id, looked up on first use by an option-limited field
        $excludeSubmissionId = null;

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

            // Option limits and usage counts for choice fields; an edited submission's own
            // selection does not count against it (same rule as the server-side check)
            if (!empty($config['optionLimits']) && !empty($options)) {
                $excludeSubmissionId ??= $submissionUuid ? ($this->getSubmissionIdByUuid($submissionUuid) ?: 0) : 0;
                $q['optionLimits'] = $config['optionLimits'];
                $q['optionCounts'] = $this->getOptionUsageCounts((int) $field->id, $field->field_type, $excludeSubmissionId ?: null);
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
     * Every section is checked against the tournament's form tree: the form must belong to the
     * tournament, each answer to a field of that form, and the parent submission to the form's parent
     * form in the same tournament.
     *
     * @param array $data Payload: { tournament_id, captcha?, sections: [{ form_definition_id, uuid, parent_uuid, fields: [{ fieldId, answer }] }] }
     * @return array Result with status, submission UUIDs and email warnings
     */
    public function submitForm(array $data): array
    {
        $tournamentId = (int) ($data['tournament_id'] ?? 0);

        if (!$tournamentId) {
            throw new ValidationException('Missing tournament_id.');
        }

        // Verify tournament is open
        $tournament = $this->getTournament($tournamentId);
        if (!$tournament || !TournamentStatus::acceptsWrites($tournament->status)) {
            throw new ValidationException('This registration is not currently accepting submissions.');
        }

        $sections = $data['sections'] ?? [];
        if (empty($sections) || !is_array($sections) || count($sections) > self::MAX_SECTIONS) {
            throw new ValidationException('No form sections provided.');
        }

        $validator = $this->getSubmissionValidator();

        // A new registration (root form) is the public entry point and the one gated by captcha
        foreach ($sections as $section) {
            $formDef = $validator->getFormDefinition($tournamentId, (int) ($section['form_definition_id'] ?? 0));
            if ($formDef->relationship_type === 'root') {
                $this->verifyCaptcha($data['captcha'] ?? '');
                break;
            }
        }

        $createdSubmissions = $this->withTournamentLock($tournamentId, function () use ($tournamentId, $sections, $validator) {
            $db = $this->getDatabase();
            $created = [];
            $uuidToId = [];          // uuid => submission id (this request)
            $uuidToFormDef = [];     // uuid => form definition id (this request)
            $pendingChildren = [];   // "parentId:formDefId" => count added in this request

            $db->transactionStart();

            try {
                foreach ($sections as $section) {
                    if (!is_array($section)) {
                        throw new ValidationException('Malformed form data.');
                    }

                    $formDef = $validator->getFormDefinition($tournamentId, (int) ($section['form_definition_id'] ?? 0));
                    $uuid = SubmissionValidator::assertUuid($section['uuid'] ?? '');
                    $fields = $section['fields'] ?? [];
                    if (!is_array($fields) || count($fields) > self::MAX_FIELDS_PER_SECTION) {
                        throw new ValidationException('Malformed form data.');
                    }

                    if (isset($uuidToId[$uuid]) || $this->getSubmissionIdByUuid($uuid)) {
                        throw new ValidationException('This form has already been submitted.');
                    }

                    $parentSubmissionId = $this->resolveParentForNewSection(
                        $formDef,
                        $section['parent_uuid'] ?? null,
                        $tournamentId,
                        $uuidToId,
                        $uuidToFormDef
                    );

                    if ($formDef->relationship_type === 'linked'
                        && $this->getLinkedSubmission((int) $parentSubmissionId, (int) $formDef->id)) {
                        throw new ValidationException('"' . $formDef->title . '" has already been submitted for this registration.');
                    }

                    if ($formDef->relationship_type === 'sub_form') {
                        $key = $parentSubmissionId . ':' . $formDef->id;
                        $pendingChildren[$key] = ($pendingChildren[$key] ?? 0) + 1;
                        $existing = isset($uuidToId[$section['parent_uuid']])
                            ? 0
                            : count($this->getChildSubmissionsByFormDef((int) $parentSubmissionId, (int) $formDef->id));
                        if ($existing + $pendingChildren[$key] > (int) $formDef->max_instances) {
                            throw new ValidationException('No more than ' . (int) $formDef->max_instances . ' "' . $formDef->title . '" entries are allowed.');
                        }
                    }

                    $values = $validator->normaliseAnswers($formDef, $fields);
                    $fieldDefs = $validator->getFields((int) $formDef->id);

                    $this->validateOptionLimits($values, $fieldDefs);
                    $this->getScheduleValidator()->validateScheduleSelection($values, $formDef, $fieldDefs, null);

                    $now = Factory::getDate()->toSql();
                    $submission = (object) [
                        'uuid' => $uuid,
                        'tournament_id' => $tournamentId,
                        'form_definition_id' => (int) $formDef->id,
                        'parent_submission_id' => $parentSubmissionId,
                        'status' => 'submitted',
                        'submitted_by_email' => $validator->findSubmitterEmail((int) $formDef->id, $values),
                        'created' => $now,
                        'modified' => $now,
                    ];

                    $db->insertObject('#__regforms_submissions', $submission);
                    $submissionId = (int) $db->insertid();
                    $uuidToId[$uuid] = $submissionId;
                    $uuidToFormDef[$uuid] = (int) $formDef->id;

                    foreach ($values as $fieldId => $value) {
                        $valueRow = (object) [
                            'submission_id' => $submissionId,
                            'field_id' => (int) $fieldId,
                            'value' => $value,
                        ];
                        $db->insertObject('#__regforms_submission_values', $valueRow);
                    }

                    $created[] = [
                        'uuid' => $uuid,
                        'form_definition_id' => (int) $formDef->id,
                        'submission_id' => $submissionId,
                    ];
                }

                $db->transactionCommit();
            } catch (\Throwable $e) {
                $db->transactionRollback();
                throw $e;
            }

            return $created;
        });

        // Send emails after successful commit
        $warnings = $this->getEmailService()->sendSubmissionEmails($tournamentId, $createdSubmissions);

        return [
            'status' => 'OK',
            'submissions' => $createdSubmissions,
            'warnings' => $warnings,
        ];
    }

    /**
     * Resolve and check the parent of a new section.
     *
     * Root forms take no parent. Sub-forms and linked forms need a parent submission of their
     * parent form, either created earlier in this request or already stored in this tournament.
     */
    private function resolveParentForNewSection(object $formDef, mixed $parentUuid, int $tournamentId, array $uuidToId, array $uuidToFormDef): ?int
    {
        if ($formDef->relationship_type === 'root') {
            if (!empty($parentUuid)) {
                throw new ValidationException('Malformed form data.');
            }
            return null;
        }

        $parentUuid = SubmissionValidator::assertUuid($parentUuid ?? '');

        if (isset($uuidToId[$parentUuid])) {
            $parentFormDefId = $uuidToFormDef[$parentUuid];
            $parentId = $uuidToId[$parentUuid];
        } else {
            $parent = $this->getSubmissionByUuid($parentUuid);
            if (!$parent || (int) $parent->tournament_id !== $tournamentId) {
                throw new ValidationException('The registration this form belongs to was not found.');
            }
            $parentFormDefId = (int) $parent->form_definition_id;
            $parentId = (int) $parent->id;
        }

        if ($parentFormDefId !== (int) $formDef->parent_form_id) {
            throw new ValidationException('This form does not belong to that registration.');
        }

        return $parentId;
    }

    /**
     * fieldId => value currently stored for a submission.
     */
    private function getStoredValues(int $submissionId): array
    {
        $db = $this->getDatabase();

        return $db->setQuery(
            $db->getQuery(true)
                ->select([$db->quoteName('field_id'), $db->quoteName('value')])
                ->from($db->quoteName('#__regforms_submission_values'))
                ->where($db->quoteName('submission_id') . ' = ' . (int) $submissionId)
        )->loadAssocList('field_id', 'value') ?: [];
    }

    private function getSubmissionIdByUuid(string $uuid): int
    {
        $db = $this->getDatabase();

        return (int) $db->setQuery(
            $db->getQuery(true)
                ->select('id')
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('uuid') . ' = ' . $db->quote($uuid))
        )->loadResult();
    }

    /**
     * Load a submission header (with its tournament status and relationship type) by UUID.
     */
    public function getSubmissionByUuid(string $uuid): ?object
    {
        if (!SubmissionValidator::isUuid($uuid)) {
            return null;
        }

        $db = $this->getDatabase();

        return $db->setQuery(
            $db->getQuery(true)
                ->select('s.*, t.status AS tournament_status, fd.relationship_type, fd.parent_form_id')
                ->from($db->quoteName('#__regforms_submissions', 's'))
                ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('s.tournament_id'))
                ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
                ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($uuid))
        )->loadObject() ?: null;
    }

    /**
     * Delete a sub-form entry and all its descendant submissions (children, grandchildren, etc.).
     * Submission values are cascade-deleted by the database. Root registrations and linked forms
     * cannot be deleted from the public site.
     */
    public function deleteSubmission(string $uuid): void
    {
        $db = $this->getDatabase();

        $submission = $this->getSubmissionByUuid($uuid);
        if (!$submission) {
            throw new ValidationException('Submission not found.');
        }
        if (!TournamentStatus::acceptsWrites($submission->tournament_status)) {
            throw new ValidationException('This registration is not currently accepting changes.');
        }
        if ($submission->relationship_type !== 'sub_form') {
            throw new ValidationException('Only individual entries can be deleted.');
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
        } catch (\Throwable $e) {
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
        $uuid = SubmissionValidator::assertUuid($data['submission_uuid'] ?? '');
        $fields = $data['fields'] ?? [];

        // Support sections-based payload (fields nested inside sections array)
        if (empty($fields) && !empty($data['sections']) && is_array($data['sections'])) {
            foreach ($data['sections'] as $section) {
                $fields = array_merge($fields, is_array($section['fields'] ?? null) ? $section['fields'] : []);
            }
        }
        if (!is_array($fields) || count($fields) > self::MAX_FIELDS_PER_SECTION) {
            throw new ValidationException('Malformed form data.');
        }

        $submission = $this->getSubmissionByUuid($uuid);
        if (!$submission) {
            throw new ValidationException('Submission not found.');
        }
        if (!TournamentStatus::acceptsWrites($submission->tournament_status)) {
            throw new ValidationException('This registration is no longer accepting edits.');
        }

        $validator = $this->getSubmissionValidator();
        $formDef = $validator->getFormDefinition((int) $submission->tournament_id, (int) $submission->form_definition_id);

        $this->withTournamentLock((int) $submission->tournament_id, function () use ($submission, $formDef, $fields, $validator) {
            $db = $this->getDatabase();
            $db->transactionStart();

            try {
                $values = $validator->normaliseAnswers($formDef, $fields);
                $fieldDefs = $validator->getFields((int) $formDef->id);

                $previous = $this->getStoredValues((int) $submission->id);
                $this->validateOptionLimits($values, $fieldDefs, (int) $submission->id, $previous);
                $this->getScheduleValidator()->validateScheduleSelection($values, $formDef, $fieldDefs, (int) $submission->id, $previous);

                foreach ($values as $fieldId => $value) {
                    $db->setQuery(
                        'INSERT INTO ' . $db->quoteName('#__regforms_submission_values')
                        . ' (' . $db->quoteName('submission_id') . ', ' . $db->quoteName('field_id') . ', ' . $db->quoteName('value') . ')'
                        . ' VALUES (' . (int) $submission->id . ', ' . (int) $fieldId . ', ' . $db->quote($value) . ')'
                        . ' ON DUPLICATE KEY UPDATE ' . $db->quoteName('value') . ' = VALUES(' . $db->quoteName('value') . ')'
                    )->execute();
                }

                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__regforms_submissions'))
                    ->set($db->quoteName('status') . ' = ' . $db->quote('edited'))
                    ->set($db->quoteName('modified') . ' = ' . $db->quote(Factory::getDate()->toSql()))
                    ->where($db->quoteName('id') . ' = ' . (int) $submission->id);
                $email = $validator->findSubmitterEmail((int) $formDef->id, $values);
                if ($email !== null) {
                    $query->set($db->quoteName('submitted_by_email') . ' = ' . $db->quote($email));
                }
                $db->setQuery($query)->execute();

                $db->transactionCommit();
            } catch (\Throwable $e) {
                $db->transactionRollback();
                throw $e;
            }
        });

        // Send edit-notification emails
        $warnings = $this->getEmailService()->sendEditEmails($submission);

        return ['status' => 'OK', 'uuid' => $uuid, 'warnings' => $warnings];
    }

    /**
     * Get submission values as a field_name => value map.
     */
    public function getSubmissionValuesMap(string $uuid): array
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select('ff.name, sv.value')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_submission_values', 'sv') . ' ON ' . $db->quoteName('sv.submission_id') . ' = ' . $db->quoteName('s.id'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('sv.field_id'))
            ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($uuid));

        $rows = $db->setQuery($query)->loadObjectList() ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[$row->name] = $row->value;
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
    public function resendSubmissionEmail(string $submissionUuid): int
    {
        $submission = $this->getSubmissionByUuid($submissionUuid);
        if (!$submission) {
            throw new ValidationException('Submission not found.');
        }
        if (!TournamentStatus::allowsResend($submission->tournament_status)) {
            throw new ValidationException('This registration is not open.');
        }

        return $this->getEmailService()->resendSubmissionEmail((int) $submission->id);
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
    public function getScheduleContext(int $fieldId, string $parentSubmissionUuid, ?string $editSubmissionUuid = null, bool $isManager = false): array
    {
        return $this->getScheduleValidator()->getScheduleContext($fieldId, $parentSubmissionUuid, $editSubmissionUuid, [$this, 'getFormDefinitionById'], $isManager);
    }

    /**
     * Count how many submissions have selected each timeslot for a given SCHEDULE field.
     */
    public function getScheduleSlotUsageCounts(int $fieldId, ?int $excludeSubmissionId = null): array
    {
        return $this->getScheduleValidator()->getScheduleSlotUsageCounts($fieldId, $excludeSubmissionId);
    }
}
