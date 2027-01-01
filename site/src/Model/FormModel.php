<?php

namespace Joomla\Component\Regforms\Site\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Captcha\Captcha;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\EmailService;
use Joomla\Component\Regforms\Site\Service\PairCheck;
use Joomla\Component\Regforms\Site\Service\TeamKeys;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Component\Regforms\Site\Service\Answers;
use Joomla\Component\Regforms\Site\Service\BlockClash;
use Joomla\Component\Regforms\Site\Service\FillFrom;
use Joomla\Component\Regforms\Site\Service\FormName;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\OptionLimits;
use Joomla\Component\Regforms\Site\Service\RuleCleanup;
use Joomla\Component\Regforms\Site\Service\ShowRules;
use Joomla\Component\Regforms\Site\Service\ShownAnswers;
use Joomla\Component\Regforms\Site\Service\SubmissionTree;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Component\Regforms\Site\Service\TournamentMutex;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;
use Joomla\Component\Regforms\Site\Service\ValueWriter;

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
     * Get the (first) division of a tournament.
     */
    public function getDivisionFormDefinition(int $tournamentId): ?object
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->where($db->quoteName('relationship_type') . ' = ' . $db->quote('division'))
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

    private function optionLimits(): OptionLimits
    {
        return new OptionLimits($this->getDatabase());
    }

    private function ruleCleanup(): RuleCleanup
    {
        return new RuleCleanup($this->getDatabase(), $this->getSubmissionValidator());
    }

    /**
     * Run $fn while holding a per-tournament named lock, so capacity checks and the inserts that
     * depend on them cannot interleave between concurrent requests. The lock is taken before the
     * transaction starts, so the transaction's reads see every previously committed submission.
     */
    private function withTournamentLock(int $tournamentId, callable $fn): mixed
    {
        return TournamentMutex::run($this->getDatabase(), $tournamentId, $fn);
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
            throw new ValidationException(Text::sprintf('COM_REGFORMS_UNAVAILABLE', $ref));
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
            throw new ValidationException(Text::_('COM_REGFORMS_CAPTCHA_FAILED'));
        }
    }

    /**
     * Build the form structure JSON for the frontend renderer.
     *
     * Show rules (#6): a rule whose source is on the page (this form, or with $parentOnPage the form of the
     * page's main section) goes to the browser as 'showWhen'; one whose source is a stored entry above is
     * decided here ('ruleHidden') without putting that entry's answer in the page. $aboveUuid: the stored entry above
     * a sub-form template's parent section (not its own parent, which is the unsaved main section).
     */
    public function getFormStructure(int $formDefId, ?string $fkValue = null, ?string $submissionUuid = null, bool $parentOnPage = false, ?string $aboveUuid = null): array
    {
        $formDef = $this->getFormDefinitionById($formDefId);
        if (!$formDef) {
            return ['error' => Text::_('COM_REGFORMS_ERR_FORM_GONE')];
        }

        $validator = $this->getSubmissionValidator();
        $rules = [];
        foreach ($validator->formRules($formDef) as [$fid, $rule]) {
            if ($rule !== null) {
                $rules[$fid] = $rule;
            }
        }
        $onPage = array_flip(array_keys($validator->getFields((int) $formDef->id)));
        if ($parentOnPage && $formDef->parent_form_id) {
            $onPage += array_flip(array_keys($validator->getFields((int) $formDef->parent_form_id)));
        }
        // The stored entry right above the page's sections: $aboveUuid (a sub-form template), the parent of a new entry,
        // or the edited entry's parent. Show rules on its answers are decided here; Fill from starts questions with them.
        $aboveUuid ??= $fkValue;
        $aboveIdOnce = null;
        $aboveId = function () use (&$aboveIdOnce, $aboveUuid, $submissionUuid): int {
            return $aboveIdOnce ??= (int) ($aboveUuid ? $this->getSubmissionIdByUuid($aboveUuid)
                : ($submissionUuid ? ($this->getSubmissionByUuid($submissionUuid)->parent_submission_id ?? 0) : 0));
        };
        $storedAbove = [];
        if ($rules) {
            $storedAbove = $aboveId() ? $this->ruleCleanup()->chainAnswers($aboveId()) : [];
        }
        $chainAbove = null;
        $hiddenAbove = null;

        // Pre-fill from existing submission if editing
        $existingData = null;
        if ($submissionUuid) {
            $existingData = $this->getSubmissionValuesMap($submissionUuid);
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

        // Timestamp for divisions and linked forms
        if (in_array($formDef->relationship_type, ['division', 'linked'])) {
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

            if (isset($rules[(int) $field->id])) {
                $rule = $rules[(int) $field->id];
                if (isset($onPage[$rule['fieldId']])) {
                    // A multi-column source: the page gets its key column and the rule's column only
                    $q['showWhen'] = isset($rule['table']) ? ['table' => MultiColumn::only($rule['table'], [$rule['column']])] + $rule : $rule;
                } elseif (!ShowRules::matches($rule, $storedAbove[$rule['fieldId']] ?? '')) {
                    $q['ruleHidden'] = true;
                }
            }

            // Pre-fill from existing submission (edit mode)
            if ($existingData && isset($existingData[$field->name])) {
                $q['answer'] = $existingData[$field->name];
            }

            // Options
            $options = $field->options ? json_decode($field->options, true) : null;
            if (!empty($options)) {
                $q['options'] = $options;
            }

            // Fill from (#79, Starting value): an unanswered question (new entry, or nothing or '' stored) starts with the
            // answer above — hidden answers left out, a choice the question lacks not filled. No code matching.
            $fill = FillFrom::of($field->field_config);
            if ($fill && $fill['mode'] === 'start' && (string) ($q['answer'] ?? '') === '') {
                $chainAbove ??= $aboveId() ? $this->shownAnswers()->chainValues($aboveId()) : [];
                $value = (string) ($chainAbove[$fill['fieldId']] ?? '');
                if ($field->field_type === MultiColumn::TYPE) {
                    // The source's row by its key (same column codes): filled when this question's table has that key
                    $key = MultiColumn::keyOf(MultiColumn::table($validator->fieldById($fill['fieldId'])->config ?? []), $value);
                    if ($key !== '' && MultiColumn::rowByKey(MultiColumn::table((string) $field->field_config), $key) !== null) {
                        $q['answer'] = $key;
                    }
                } elseif ($value !== '' && FillFrom::fits((string) $field->field_type, $value, is_array($options) ? $options : [])) {
                    $q['answer'] = $value;
                }
            }

            // Display only and Write back (#78, #80): one copy - the answer of the question it fills from, in the entry
            // above; Write back also takes that question's choices and settings. Hidden when a rule hides that answer.
            $config = $field->field_config ? json_decode($field->field_config, true) : [];
            $limitsOf = (int) $field->id;
            $limitsExclude = null;
            if (FillFrom::isOneCopy($fill)) {
                $source = $validator->fieldById($fill['fieldId']);
                $chainAbove ??= $aboveId() ? $this->shownAnswers()->chainValues($aboveId()) : [];
                $hiddenAbove ??= $aboveId() ? $this->shownAnswers()->chainHidden($aboveId()) : [];
                unset($q['answer']);
                if (!$source || isset($hiddenAbove[$fill['fieldId']])) {
                    unset($q['showWhen']);
                    $q['ruleHidden'] = true;
                }
                $value = (string) ($chainAbove[$fill['fieldId']] ?? '');
                if ($fill['mode'] === 'display') {
                    $q['displayOnly'] = true;
                    $q['required'] = false;
                    $q['displayValue'] = ShownAnswers::text((string) $field->field_type, $value, $source->config ?? null);
                } elseif ($source) {
                    $q['answer'] = $value;
                    $options = $source->optionsList ?: null;
                    unset($q['options']);
                    if (!empty($options)) {
                        $q['options'] = $options;
                    }
                    $config = $source->config + array_diff_key($config, $source->config);
                    $limitsOf = (int) $source->id;
                    $limitsExclude = $aboveId() ? ((new Answers($this->getDatabase()))->entryAbove($aboveId(), (int) $source->form_definition_id) ?: null) : null;
                }
            }

            // Multi-column question: the table's rows as choices (key, shown); the page answers with the key. A stored
            // row the table no longer has is not offered; the page says so (staleText) and the family chooses again.
            if ($field->field_type === MultiColumn::TYPE) {
                $table = MultiColumn::table($config);
                $q['choices'] = MultiColumn::choices($table);
                $stored = (string) ($q['answer'] ?? '');
                if ($stored !== '') {
                    $resolved = MultiColumn::resolve($table, $stored);
                    if ($resolved['known']) {
                        $q['answer'] = $resolved['key'];
                    } else {
                        unset($q['answer']);
                        $q['staleText'] = MultiColumn::text($table, $stored);
                    }
                }
            }

            // Type-specific config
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
            // selection does not count against it (same rule as the server-side check). A multi-column question's
            // limits are by row key (13b step 5b).
            $multi = $field->field_type === MultiColumn::TYPE;
            if (!empty($config['optionLimits']) && (!empty($options) || $multi)) {
                $excludeSubmissionId ??= $submissionUuid ? ($this->getSubmissionIdByUuid($submissionUuid) ?: 0) : 0;
                $q['optionLimits'] = $config['optionLimits'];
                // A Write back question counts the question it fills from, without the entry it writes to
                $q['optionCounts'] = $this->optionLimits()->counts($limitsOf, $field->field_type,
                    $limitsOf === (int) $field->id ? ($excludeSubmissionId ?: null) : $limitsExclude, $multi ? MultiColumn::table($config) : null);
            }

            $questions[] = $q;
        }

        return [
            'formTitle' => FormName::shown($formDef),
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
     * @param bool $isManager core.manage with a valid session token (may write to drafts)
     * @return array Result with status, submission UUIDs and email warnings
     */
    public function submitForm(array $data, bool $isManager): array
    {
        $tournamentId = (int) ($data['tournament_id'] ?? 0);

        if (!$tournamentId) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
        }

        // Verify tournament is open
        $tournament = $this->getTournament($tournamentId);
        if (!$tournament || !TournamentStatus::acceptsWrites($tournament->status, $isManager)) {
            throw new ValidationException(Text::_('COM_REGFORMS_NOT_ACCEPTING_SUBMISSIONS'));
        }

        $sections = $data['sections'] ?? [];
        if (empty($sections) || !is_array($sections) || count($sections) > self::MAX_SECTIONS) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
        }

        $validator = $this->getSubmissionValidator();

        // A new registration (division) is the public entry point and the one gated by captcha
        foreach ($sections as $section) {
            $formDef = $validator->getFormDefinition($tournamentId, (int) ($section['form_definition_id'] ?? 0));
            if ($formDef->relationship_type === 'division') {
                $this->verifyCaptcha($data['captcha'] ?? '');
                break;
            }
        }

        $createdSubmissions = $this->withTournamentLock($tournamentId, function () use ($tournamentId, $tournament, $sections, $validator, $data) {
            $db = $this->getDatabase();
            $created = [];
            $uuidToId = [];          // uuid => submission id (this request)
            $uuidToFormDef = [];     // uuid => form definition id (this request)
            $pendingChildren = [];   // "parentId:formDefId" => count added in this request
            $chainAnswers = [];      // uuid => answers of that section and the entries above it (show rules, #6)

            $db->transactionStart();

            try {
                foreach ($sections as $section) {
                    if (!is_array($section)) {
                        throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
                    }

                    $formDef = $validator->getFormDefinition($tournamentId, (int) ($section['form_definition_id'] ?? 0));
                    $uuid = SubmissionValidator::assertUuid($section['uuid'] ?? '');
                    $fields = $section['fields'] ?? [];
                    if (!is_array($fields) || count($fields) > self::MAX_FIELDS_PER_SECTION) {
                        throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
                    }

                    if (isset($uuidToId[$uuid]) || $this->getSubmissionIdByUuid($uuid)) {
                        throw new ValidationException(Text::_('COM_REGFORMS_ALREADY_SUBMITTED'));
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
                        throw new ValidationException(Text::sprintf('COM_REGFORMS_FORM_ALREADY_SUBMITTED', FormName::shown($formDef)));
                    }

                    if ($formDef->relationship_type === 'sub_form') {
                        $key = $parentSubmissionId . ':' . $formDef->id;
                        $pendingChildren[$key] = ($pendingChildren[$key] ?? 0) + 1;
                        $existing = isset($uuidToId[$section['parent_uuid']])
                            ? 0
                            : count($this->getChildSubmissionsByFormDef((int) $parentSubmissionId, (int) $formDef->id));
                        if ($existing + $pendingChildren[$key] > (int) $formDef->max_instances) {
                            throw new ValidationException(Text::sprintf('COM_REGFORMS_MAX_ENTRIES', (int) $formDef->max_instances, FormName::shown($formDef)));
                        }
                    }

                    // Show rule sources above this section: a section of this request, or the stored entries
                    $parentUuid = $section['parent_uuid'] ?? null;
                    $parentAnswers = $parentSubmissionId === null ? []
                        : ($chainAnswers[$parentUuid] ?? $this->ruleCleanup()->chainAnswers((int) $parentSubmissionId));
                    $values = $validator->normaliseAnswers($formDef, $fields, $parentAnswers);
                    [$own, $writeBack] = $validator->splitWriteBack($formDef, $values);
                    $chainAnswers[$uuid] = $values + $this->writtenBackBySource($formDef, $writeBack) + $parentAnswers;
                    $fieldDefs = $validator->getFields((int) $formDef->id);

                    $this->optionLimits()->check($own, $fieldDefs);
                    $this->getScheduleValidator()->validateScheduleSelection($own, $formDef, $fieldDefs, null, [],
                        $parentSubmissionId ? (int) $parentSubmissionId : null, ScheduleValidator::acceptedFrom($data), PairCheck::acceptedFrom($data));
                    // N8: two ticked events whose block times overlap for the team (its number in this request or stored)
                    $this->getScheduleValidator()->checkBlockClashes($own, $formDef, [], $parentAnswers);

                    $now = Factory::getDate()->toSql();
                    $submission = (object) [
                        'uuid' => $uuid,
                        'tournament_id' => $tournamentId,
                        'form_definition_id' => (int) $formDef->id,
                        'parent_submission_id' => $parentSubmissionId,
                        'status' => 'submitted',
                        'submitted_by_email' => $validator->findSubmitterEmail((int) $formDef->id, $own),
                        // Draft submissions are tests; anything added under a test entry is one too
                        'is_test' => (TournamentStatus::createsTestEntries($tournament->status)
                            || ($parentSubmissionId && $this->isTestSubmission((int) $parentSubmissionId))) ? 1 : 0,
                        'created' => $now,
                        'modified' => $now,
                    ];

                    $db->insertObject('#__regforms_submissions', $submission);
                    $submissionId = (int) $db->insertid();
                    $uuidToId[$uuid] = $submissionId;
                    $uuidToFormDef[$uuid] = (int) $formDef->id;

                    (new ValueWriter($db))->insertNew($submissionId, $own);
                    $this->writeBack($submissionId, $writeBack, $tournamentId);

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

    private function isTestSubmission(int $submissionId): bool
    {
        $db = $this->getDatabase();

        return (bool) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('is_test'))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . $submissionId)
        )->loadResult();
    }

    /**
     * Resolve and check the parent of a new section.
     *
     * Divisions take no parent. Sub-forms and linked forms need a parent submission of their
     * parent form, either created earlier in this request or already stored in this tournament.
     */
    private function resolveParentForNewSection(object $formDef, mixed $parentUuid, int $tournamentId, array $uuidToId, array $uuidToFormDef): ?int
    {
        if ($formDef->relationship_type === 'division') {
            if (!empty($parentUuid)) {
                throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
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
                throw new ValidationException(Text::_('COM_REGFORMS_PARENT_REGISTRATION_GONE'));
            }
            $parentFormDefId = (int) $parent->form_definition_id;
            $parentId = (int) $parent->id;
        }

        if ($parentFormDefId !== (int) $formDef->parent_form_id) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
        }

        return $parentId;
    }

    /** [question it fills from => answer] of an entry's Write back answers (show rules below read them there). */
    private function writtenBackBySource(object $formDef, array $writeBack): array
    {
        $fields = $this->getSubmissionValidator()->getFields((int) $formDef->id);
        $out = [];
        foreach ($writeBack as $fieldId => $value) {
            $out[(int) (FillFrom::of($fields[$fieldId]->config ?? null)['fieldId'] ?? 0)] = $value;
        }

        return $out;
    }

    /**
     * Write back (#80): each answer goes to the question it fills from, in the entry above whose form holds that
     * question - checked as that question (its option limits, for that entry), recorded in that entry's history as a
     * write-back via this entry - and the rules of that entry and the entries below it are applied again. An answer a
     * rule hides there (with the new answers) is dropped, like any hidden answer. The earlier form's edit emails are
     * not sent (Stephen, 2026-12-10).
     */
    private function writeBack(int $submissionId, array $writeBack, int $tournamentId): void
    {
        if (!$writeBack) {
            return;
        }
        $db = $this->getDatabase();
        $validator = $this->getSubmissionValidator();
        $answers = new Answers($db);
        $copies = $answers->oneCopyOf($submissionId);
        $byTarget = [];
        foreach ($writeBack as $fieldId => $value) {
            $copy = $copies[$fieldId] ?? null;
            $target = $copy ? $answers->entryAbove($submissionId, $copy['form']) : 0;
            if (!$target) {
                throw new ValidationException(Text::_('COM_REGFORMS_FORM_CHANGED'));
            }
            $byTarget[$target][$copy['source']] = $value;
        }

        foreach ($byTarget as $target => $values) {
            $entry = $db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['form_definition_id', 'parent_submission_id']))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . (int) $target))->loadObject();
            $targetDef = $validator->getFormDefinition($tournamentId, (int) $entry->form_definition_id);
            $current = $answers->forEntry($target);
            $above = $entry->parent_submission_id ? $this->ruleCleanup()->chainAnswers((int) $entry->parent_submission_id) : [];
            $shown = ShowRules::visibility($validator->formRules($targetDef), $values + $current + $above);
            $values = array_filter($values, fn ($fieldId) => $shown[$fieldId] ?? true, ARRAY_FILTER_USE_KEY);
            if (!$values) {
                continue;
            }
            $this->optionLimits()->check($values, $validator->getFields((int) $targetDef->id), $target, $current);
            if ((new ValueWriter($db))->change($target, $values, ValueWriter::WRITE_BACK, null, $submissionId)) {
                $this->ruleCleanup()->atEntry($target, $tournamentId);
            }
        }
    }

    /** fieldId => answer of an entry (Answers: a Display only or Write back question has the answer above). */
    private function getStoredValues(int $submissionId): array
    {
        return (new Answers($this->getDatabase()))->forEntry($submissionId);
    }

    /**
     * What the page needs to refuse block-event clashes live (N8): per schedule configuration whose events question is
     * on the page, its block schedule. With the team number question on the page too, the block events with their
     * team lists (the page checks as the number is typed); otherwise only the times of the team stored above (the
     * team number itself is not put in the page). Empty when no events question on the page has block events.
     *
     * @param int[] $formIds the forms on the page (main section and its sub-forms)
     */
    public function getBlockClashPage(int $tournamentId, array $formIds, ?string $aboveUuid, ?string $editUuid): array
    {
        $configs = $this->getScheduleValidator()->blockClashConfigs($tournamentId);
        if (!$configs) {
            return [];
        }
        $validator = $this->getSubmissionValidator();
        $onPage = [];
        foreach ($formIds as $formId) {
            $onPage += array_flip(array_keys($validator->getFields((int) $formId)));
        }
        $out = [];
        $above = null;
        foreach ($configs as $cfg) {
            if (!isset($onPage[$cfg['eventsFieldId']])) {
                continue;
            }
            if (isset($onPage[$cfg['teamFieldId']])) {
                $out[] = ['eventsFieldId' => $cfg['eventsFieldId'], 'teamFieldId' => $cfg['teamFieldId'],
                    'blockEvents' => array_map(fn ($be) => ['fullName' => (string) ($be['fullName'] ?? ''), 'length' => (int) ($be['length'] ?? 0),
                        'timeslots' => array_map(fn ($ts) => ['day' => (string) ($ts['day'] ?? ''), 'startTime' => (string) ($ts['startTime'] ?? ''),
                            'teams' => (string) ($ts['teams'] ?? '')], $be['timeslots'] ?? [])], $cfg['blockEvents'])];
                continue;
            }
            if ($above === null) {
                $aboveId = $aboveUuid ? $this->getSubmissionIdByUuid($aboveUuid)
                    : ($editUuid ? (int) ($this->getSubmissionByUuid($editUuid)->parent_submission_id ?? 0) : 0);
                $above = $aboveId ? $this->ruleCleanup()->chainAnswers($aboveId) : [];
            }
            $out[] = ['eventsFieldId' => $cfg['eventsFieldId'], 'teamFieldId' => 0, 'teamLabel' => Text::_('COM_REGFORMS_YOUR_TEAM'),
                'blocks' => BlockClash::blocksFor($cfg['blockEvents'], (new TeamKeys($this->getDatabase()))->of((int) $cfg['teamFieldId'], (string) ($above[$cfg['teamFieldId']] ?? '')))];
        }

        return $out;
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
     * Submission values are cascade-deleted by the database. Division entries and linked forms
     * cannot be deleted from the public site (admins delete them in the Submissions view).
     */
    public function deleteSubmission(string $uuid, bool $isManager): void
    {
        $submission = $this->getSubmissionByUuid($uuid);
        if (!$submission) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_ENTRY_GONE'));
        }
        if (!TournamentStatus::acceptsWrites($submission->tournament_status, $isManager)) {
            throw new ValidationException(Text::_('COM_REGFORMS_NOT_ACCEPTING_CHANGES'));
        }
        if ($submission->relationship_type !== 'sub_form') {
            throw new ValidationException(Text::_('COM_REGFORMS_DELETE_ONLY_ENTRIES'));
        }

        (new SubmissionTree($this->getDatabase()))->delete([(int) $submission->id]);
    }

    /**
     * Update an existing submission's field values.
     * $isManager: core.manage with a valid session token (may write to drafts).
     */
    public function updateSubmission(array $data, bool $isManager): array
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
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
        }

        $submission = $this->getSubmissionByUuid($uuid);
        if (!$submission) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_ENTRY_GONE'));
        }
        if (!TournamentStatus::acceptsWrites($submission->tournament_status, $isManager)) {
            throw new ValidationException(Text::_('COM_REGFORMS_NOT_ACCEPTING_EDITS'));
        }

        $validator = $this->getSubmissionValidator();
        $formDef = $validator->getFormDefinition((int) $submission->tournament_id, (int) $submission->form_definition_id);

        $changed = [];
        $this->withTournamentLock((int) $submission->tournament_id, function () use ($submission, $formDef, $fields, $validator, $data, &$changed) {
            $db = $this->getDatabase();
            $db->transactionStart();

            try {
                $parentAnswers = $submission->parent_submission_id ? $this->ruleCleanup()->chainAnswers((int) $submission->parent_submission_id) : [];
                $values = $validator->normaliseAnswers($formDef, $fields, $parentAnswers, $hidden);
                [$own, $writeBack] = $validator->splitWriteBack($formDef, $values);
                $fieldDefs = $validator->getFields((int) $formDef->id);

                $previous = $this->getStoredValues((int) $submission->id);
                $own = $validator->keepStoredRows($formDef, $own, $previous);
                $this->optionLimits()->check($own, $fieldDefs, (int) $submission->id, $previous);
                $this->getScheduleValidator()->validateScheduleSelection($own, $formDef, $fieldDefs, (int) $submission->id, $previous,
                    (int) $submission->parent_submission_id ?: null, ScheduleValidator::acceptedFrom($data), PairCheck::acceptedFrom($data));
                $this->getScheduleValidator()->checkBlockClashes($own, $formDef, $previous, $parentAnswers);   // N8, when the events change

                // Stored, with a history row per changed answer (#81); answers of questions a show rule now
                // hides are removed (#6), here and in the entries below this one; Write back answers go to the
                // entries above (#80), whose rules are applied again there
                $writer = new ValueWriter($db);
                $changed = $writer->change((int) $submission->id, $own, ValueWriter::EDIT);   // [[#changes]] (N34): this edit's own answers
                $writer->clear((int) $submission->id, $hidden, ValueWriter::RULE);
                $this->writeBack((int) $submission->id, $writeBack, (int) $submission->tournament_id);
                $parentAnswers = $submission->parent_submission_id ? $this->ruleCleanup()->chainAnswers((int) $submission->parent_submission_id) : [];
                $this->ruleCleanup()->below((int) $submission->id, $this->getStoredValues((int) $submission->id) + $parentAnswers, (int) $submission->tournament_id);

                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__regforms_submissions'))
                    ->set($db->quoteName('status') . ' = ' . $db->quote('edited'))
                    ->set($db->quoteName('modified') . ' = ' . $db->quote(Factory::getDate()->toSql()))
                    ->where($db->quoteName('id') . ' = ' . (int) $submission->id);
                $email = $validator->findSubmitterEmail((int) $formDef->id, $own);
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

        // Send edit-notification emails, with what this edit changed (answers a rule cleared or written back left out)
        $warnings = $this->getEmailService()->sendEditEmails($submission, $changed);

        return ['status' => 'OK', 'uuid' => $uuid, 'warnings' => $warnings];
    }

    /**
     * Get submission values as a field_name => value map.
     */
    public function getSubmissionValuesMap(string $uuid): array
    {
        $submission = $this->getSubmissionByUuid($uuid);
        if (!$submission) {
            return [];
        }
        $fields = $this->getSubmissionValidator()->getFields((int) $submission->form_definition_id);
        $map = [];
        foreach ((new Answers($this->getDatabase()))->forEntry((int) $submission->id) as $fieldId => $value) {
            if (isset($fields[$fieldId])) {
                $map[$fields[$fieldId]->name] = $value;
            }
        }

        return $map;
    }

    private ?ShownAnswers $shownAnswers = null;

    /** What a family sees of the entries (summary page, Fill from); one per model, so it caches across a page */
    private function shownAnswers(): ShownAnswers
    {
        return $this->shownAnswers ??= new ShownAnswers($this->getDatabase(), $this->getSubmissionValidator());
    }

    /**
     * Build summary data for a submission and all its descendants.
     * Used by the submission summary page (edit link).
     */
    public function getSummaryData(int $tournamentId, string $submissionUuid): array
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select('s.*, fd.title AS form_title, fd.display_title AS form_display_title, fd.relationship_type, fd.id AS form_def_id')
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

        // As in the email blocks: questions a rule hides left out
        $fields = $this->shownAnswers()->entry((int) $submission->id);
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
                    'formTitle' => FormName::shown($childDef),
                    'formDefinitionId' => (int) $childDef->id,
                    'entries' => $entries,
                ];
            } elseif ($childDef->relationship_type === 'linked') {
                $linkedSub = $this->getLinkedSubmission((int) $submission->id, (int) $childDef->id);
                $linkedForms[] = [
                    'formTitle' => FormName::shown($childDef),
                    'formDefinitionId' => (int) $childDef->id,
                    'submitted' => $linkedSub !== null,
                    'submissionUuid' => $linkedSub ? $linkedSub->uuid : null,
                    'status' => $linkedSub ? $linkedSub->status : null,
                ];
            }
        }

        return [
            'uuid' => $submission->uuid,
            'formTitle' => FormName::shown((object) ['title' => $submission->form_title, 'display_title' => $submission->form_display_title]),
            'formDefinitionId' => (int) $submission->form_def_id,
            'relationshipType' => $submission->relationship_type,
            'status' => $submission->status,
            'fields' => $fields,
            'subFormGroups' => $subFormGroups,
            'linkedForms' => $linkedForms,
        ];
    }

    /**
     * Get child submissions for a specific parent and form definition.
     */
    private function getChildSubmissionsByFormDef(int $parentSubmissionId, int $formDefId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('s.*, fd.title AS form_title, fd.display_title AS form_display_title, fd.relationship_type, fd.id AS form_def_id')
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
    public function resendSubmissionEmail(string $submissionUuid, bool $isManager): int
    {
        $submission = $this->getSubmissionByUuid($submissionUuid);
        if (!$submission) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_ENTRY_GONE'));
        }
        if (!TournamentStatus::allowsResend($submission->tournament_status, $isManager)) {
            throw new ValidationException(Text::_('COM_REGFORMS_NOT_OPEN'));
        }

        return $this->getEmailService()->resendSubmissionEmail((int) $submission->id);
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
