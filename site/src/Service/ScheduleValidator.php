<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Database\DatabaseInterface;

class ScheduleValidator
{
    /** Selection states a stored value may carry, per schedule variant (mirrors schedule-timeline.js). */
    public const VARIANT_STATES = [
        'single_select' => ['selected'],
        'availability' => ['preferred', 'available', 'if_needed', 'not_available'],
    ];

    public const NOT_PARTICIPATING = 'Will not participate';

    private DatabaseInterface $db;

    public function __construct(DatabaseInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Build a full time string from separate day and startTime fields.
     * Returns "Day HH:MM" if day is present, or just "HH:MM" if not.
     */
    public function fullStartTime(array $ts): string
    {
        $day = $ts['day'] ?? '';
        $time = $ts['startTime'] ?? '';
        return $day !== '' ? $day . ' ' . $time : $time;
    }

    /**
     * Parse a schedule time string into minutes from midnight on day 0.
     * Accepts "Mon 09:00" (day + time) or "09:00" (time only).
     */
    public function parseScheduleTime(string $startTime): int
    {
        return ScheduleConflicts::minutes($startTime);
    }

    /**
     * Count how many submissions have selected each timeslot for a given SCHEDULE field, and for the questions it shares
     * its timeslots with (SharedSlots: one pool of places).
     */
    public function getScheduleSlotUsageCounts(int $fieldId, ?int $excludeSubmissionId = null): array
    {
        $db = $this->db;
        $config = (string) $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('field_config'))
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('id') . ' = ' . (int) $fieldId))->loadResult();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('sv.value'), $db->quoteName('sv.submission_id')])
            ->from($db->quoteName('#__regforms_submission_values', 'sv'))
            ->whereIn($db->quoteName('sv.field_id'), SharedSlots::group((int) $fieldId, $config))
            ->where($db->quoteName('sv.value') . ' != ' . $db->quote(''));

        if ($excludeSubmissionId) {
            $query->where($db->quoteName('sv.submission_id') . ' != ' . (int) $excludeSubmissionId);
        }

        return self::tallySlotValues($db->setQuery($query)->loadColumn() ?: []);
    }

    /**
     * Count timeslot usage from stored SCHEDULE values.
     * Values look like "Mon 09:00:selected" or "Mon 09:00:preferred | Mon 09:20:if_needed";
     * a trailing ":state" is stripped, a bare "HH:MM" is kept as is.
     */
    public static function tallySlotValues(array $values): array
    {
        $counts = [];
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value === '') continue;

            foreach (array_map('trim', explode('|', $value)) as $part) {
                if ($part === '') continue;
                $colonPos = strrpos($part, ':');
                $slot = ($colonPos !== false && !ctype_digit(substr($part, $colonPos + 1)))
                    ? trim(substr($part, 0, $colonPos))
                    : $part;
                if ($slot !== '') {
                    $counts[$slot] = ($counts[$slot] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * Read a form definition's schedule_config as an array.
     */
    public static function scheduleConfigOf(?object $formDef): array
    {
        if (!$formDef || empty($formDef->schedule_config)) {
            return [];
        }

        return is_string($formDef->schedule_config)
            ? (json_decode($formDef->schedule_config, true) ?: [])
            : (array) $formDef->schedule_config;
    }

    /**
     * Get the full schedule context needed by the frontend to render a SCHEDULE field.
     *
     * The parent (team) submission is taken from the submission being edited when $editSubmissionUuid
     * is given, so edit pages never need to expose the parent's UUID to the browser.
     * $isManager: the visitor has core.manage (sees draft tournaments in test mode).
     */
    public function getScheduleContext(int $fieldId, string $parentSubmissionUuid, ?string $editSubmissionUuid, callable $getFormDefinitionById, bool $isManager = false): array
    {
        $db = $this->db;

        // 1. Load the SCHEDULE field definition
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('id') . ' = ' . (int) $fieldId);
        $fieldDef = $db->setQuery($query)->loadObject();

        if (!$fieldDef || $fieldDef->field_type !== 'SCHEDULE') {
            throw new ValidationException(Text::_('COM_REGFORMS_SCHED_NO_QUESTION'));
        }

        $fieldConfig = $fieldDef->field_config ? json_decode($fieldDef->field_config, true) : [];

        // 2. Load the form definition and its schedule_config
        $formDef = $getFormDefinitionById((int) $fieldDef->form_definition_id);
        if (!$formDef) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_FORM_GONE'));
        }

        // Schedule data is visible only where the tournament's pages are
        $status = (string) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('status'))
                ->from($db->quoteName('#__regforms_tournaments'))
                ->where($db->quoteName('id') . ' = ' . (int) $formDef->tournament_id)
        )->loadResult();
        if (!TournamentStatus::isPublic($status, $isManager)) {
            throw new ValidationException(Text::_('COM_REGFORMS_SCHED_NO_QUESTION'));
        }

        $schedConfig = self::scheduleConfigOf($formDef);

        $variant = $schedConfig['variant'] ?? 'single_select';

        // 3. Resolve the parent submission and check it is a parent of this field's form
        $excludeSubId = null;
        if ($editSubmissionUuid) {
            $edit = $this->loadSubmission(SubmissionValidator::assertUuid($editSubmissionUuid));
            if (!$edit || (int) $edit->form_definition_id !== (int) $formDef->id) {
                throw new ValidationException(Text::_('COM_REGFORMS_ERR_ENTRY_GONE'));
            }
            $excludeSubId = (int) $edit->id;
            $parentSubmissionId = (int) $edit->parent_submission_id;
        } else {
            $parent = $this->loadSubmission(SubmissionValidator::assertUuid($parentSubmissionUuid));
            if (!$parent || (int) $parent->form_definition_id !== (int) $formDef->parent_form_id) {
                throw new ValidationException(Text::_('COM_REGFORMS_ERR_PARENT_GONE'));
            }
            $parentSubmissionId = (int) $parent->id;
        }

        if (!$parentSubmissionId) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_PARENT_GONE'));
        }

        // 4. The team: its students in this event, and the block events they are in (at the team's times)
        $team = $this->teamContext($parentSubmissionId, $schedConfig);
        $students = [];
        $eventFullName = $fieldConfig['fullName'] ?? '';

        foreach ($team['students'] as $st) {
            if (!in_array($eventFullName, $st['events'])) {
                continue;
            }

            $blockedIntervals = [];
            $passingTimeIntervals = [];
            foreach ($team['blocks'] as $b) {
                if (!in_array($b['fullName'], $st['events'])) {
                    continue;
                }
                $startMin = $this->parseScheduleTime($b['startTime']);
                $endMin = $startMin + $b['length'];
                $bePassing = $b['passingTime'];

                $blockedIntervals[] = [
                    'start' => $startMin,
                    'end' => $endMin,
                    'startTime' => $b['startTime'],
                    'abbreviation' => $b['abbreviation'],
                    'fullName' => $b['fullName'],
                    'passingStart' => $startMin - $bePassing,
                    'passingEnd' => $endMin + $bePassing,
                    'passingLength' => $bePassing,
                ];

                if ($bePassing > 0) {
                    $passingTimeIntervals[] = [
                        'start' => $endMin,
                        'end' => $endMin + $bePassing,
                        'abbreviation' => $b['abbreviation'],
                    ];
                    if ($startMin - $bePassing >= 0) {
                        $passingTimeIntervals[] = [
                            'start' => $startMin - $bePassing,
                            'end' => $startMin,
                            'abbreviation' => $b['abbreviation'],
                        ];
                    }
                }
            }

            $students[] = [
                'name' => $st['name'],
                'blockedIntervals' => $blockedIntervals,
                'passingTimeIntervals' => $passingTimeIntervals,
            ];
        }

        // 9. Compute timeslot usage counts (excluding the submission being edited)
        $usageCounts = $this->getScheduleSlotUsageCounts($fieldId, $excludeSubId);

        // 10. Build timeslot data with usage
        $timeslots = [];
        foreach (($fieldConfig['timeslots'] ?? []) as $ts) {
            $startTime = $this->fullStartTime($ts);
            $capacity = $variant === 'availability' ? 0 : (int) ($ts['capacity'] ?? 1);
            $timeslots[] = [
                'startTime' => $startTime,
                'capacity' => $capacity,
                'usedCount' => $usageCounts[$startTime] ?? 0,
            ];
        }

        return [
            'variant' => $variant,
            'eventFullName' => $eventFullName,
            'eventAbbreviation' => $fieldConfig['abbreviation'] ?? '',
            'eventLength' => (int) ($fieldConfig['length'] ?? 0),
            'passingTime' => (int) ($fieldConfig['passingTime'] ?? 0),
            // U10: a conflict with a block event or another question's pick may be confirmed instead of refused
            'allowConflicts' => !empty($fieldConfig['allowConflicts']),
            'students' => $students,
            'timeslots' => $timeslots,
            // Phase 13a: the pairs this team is in for a paired question (the partner as people read it, its stored pick),
            // the allowed combinations and whether a coach may pick a time that breaks the rule
            'pairs' => $pairs = (new PairCheck($db))->forPage($formDef, (int) $fieldId, (string) $team['team'], (int) ($fieldConfig['length'] ?? 0)),
            'pairAllow' => $pairs ? PairConfig::of($schedConfig)['allow'] : null,
            'pairMayBreak' => $pairs ? PairConfig::of($schedConfig)['coachesMayBreak'] : null,
        ];
    }

    /**
     * The team behind a self-schedule entry as the schedule sees it: its team number (the parent entry's answer to
     * the configuration's team number question), its students (sub-form entries under the parent: name and events)
     * and the block-event times its team number is listed in. The widget (getScheduleContext()), the conflict check
     * and the admin's conflict flags read it.
     *
     * @return array{team: string, students: array[], blocks: array[]}
     */
    public function teamContext(int $parentSubmissionId, array $schedConfig): array
    {
        return $this->teamContexts([$parentSubmissionId], $schedConfig)[$parentSubmissionId];
    }

    /**
     * teamContext() of many parent entries in four queries.
     *
     * @param int[] $parentIds
     * @return array<int, array{team: string, students: array[], blocks: array[]}>
     */
    public function teamContexts(array $parentIds, array $schedConfig): array
    {
        $db = $this->db;
        $refs = $schedConfig['fieldRefs'] ?? [];
        $teamFieldId = (int) ($refs['teamNumberFieldId'] ?? 0);
        $nameFieldId = (int) ($refs['studentNameFieldId'] ?? 0);
        $eventsFieldId = (int) ($refs['studentEventsFieldId'] ?? 0);
        $parentIds = array_values(array_unique(array_map('intval', $parentIds)));
        $values = function (array $submissionIds, array $fieldIds) use ($db): array {
            $fieldIds = array_values(array_filter($fieldIds));
            $out = [];
            if (!$submissionIds || !$fieldIds) {
                return $out;
            }
            foreach (array_chunk($submissionIds, 1000) as $chunk) {
                foreach ($db->setQuery($db->getQuery(true)
                    ->select($db->quoteName(['submission_id', 'field_id', 'value']))
                    ->from($db->quoteName('#__regforms_submission_values'))
                    ->whereIn($db->quoteName('submission_id'), $chunk)
                    ->whereIn($db->quoteName('field_id'), $fieldIds))->loadObjectList() ?: [] as $row) {
                    $out[(int) $row->submission_id][(int) $row->field_id] = (string) $row->value;
                }
            }

            return $out;
        };

        $teams = $values($parentIds, [$teamFieldId]);
        $keys = new TeamKeys($db);
        $children = [];
        foreach (array_chunk($parentIds, 1000) as $chunk) {
            foreach ($db->setQuery($db->getQuery(true)
                ->select(['s.id', 's.parent_submission_id'])
                ->from($db->quoteName('#__regforms_submissions', 's'))
                ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd')
                    . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
                ->whereIn($db->quoteName('s.parent_submission_id'), $chunk)
                ->where($db->quoteName('fd.relationship_type') . ' = ' . $db->quote('sub_form'))
                ->order($db->quoteName('s.id')))->loadObjectList() ?: [] as $row) {
                $children[(int) $row->parent_submission_id][] = (int) $row->id;
            }
        }
        $answers = $values(array_merge([], ...array_values($children)), [$nameFieldId, $eventsFieldId]);

        $out = [];
        foreach ($parentIds as $parentId) {
            $team = $keys->of($teamFieldId, (string) ($teams[$parentId][$teamFieldId] ?? ''));
            $students = [];
            foreach ($children[$parentId] ?? [] as $id) {
                $events = $answers[$id][$eventsFieldId] ?? '';
                $students[] = [
                    'id' => $id,
                    'name' => $answers[$id][$nameFieldId] ?? '',
                    'events' => $events !== '' ? array_map('trim', explode('|', $events)) : [],
                ];
            }
            $blocks = [];
            foreach ($schedConfig['blockEvents'] ?? [] as $be) {
                foreach ($be['timeslots'] ?? [] as $ts) {
                    if (TeamList::contains((string) ($ts['teams'] ?? ''), $team)) {
                        $blocks[] = [
                            'fullName' => $be['fullName'] ?? '',
                            'abbreviation' => $be['abbreviation'] ?? '',
                            'startTime' => $this->fullStartTime($ts),
                            'length' => (int) ($be['length'] ?? 0),
                            'passingTime' => (int) ($be['passingTime'] ?? 0),
                        ];
                    }
                }
            }
            $out[$parentId] = ['team' => $team, 'students' => $students, 'blocks' => $blocks];
        }

        return $out;
    }

    /** @var array<int, array> tournament id => blockClashConfigs() */
    private array $blockClashConfigs = [];

    /**
     * The schedule configurations whose block events apply to an events question (N8): per self-schedule form with
     * block events and a Student Events Field, [eventsFieldId, teamFieldId, blockEvents].
     *
     * @return array<int, array{eventsFieldId: int, teamFieldId: int, blockEvents: array}>
     */
    public function blockClashConfigs(int $tournamentId): array
    {
        if (!isset($this->blockClashConfigs[$tournamentId])) {
            $db = $this->db;
            $out = [];
            foreach ($db->setQuery($db->getQuery(true)
                ->select($db->quoteName('schedule_config'))
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
                ->where($db->quoteName('schedule_config') . ' IS NOT NULL')
                ->order($db->quoteName('id')))->loadColumn() ?: [] as $raw) {
                $config = json_decode((string) $raw, true);
                $events = (int) ($config['fieldRefs']['studentEventsFieldId'] ?? 0);
                if (is_array($config) && $events && !empty($config['blockEvents']) && is_array($config['blockEvents'])) {
                    $out[] = ['eventsFieldId' => $events, 'teamFieldId' => (int) ($config['fieldRefs']['teamNumberFieldId'] ?? 0),
                        'blockEvents' => $config['blockEvents']];
                }
            }
            $this->blockClashConfigs[$tournamentId] = $out;
        }

        return $this->blockClashConfigs[$tournamentId];
    }

    /**
     * Refuse an events answer whose block events overlap for the team (N8, BlockClash). Checked only when the answer
     * is new or changed: a stored clash is kept until the events change (it shows in the admin). The team number is
     * the parent's answer (this request or stored), or this entry's when the events and team questions share a form.
     *
     * @param array $values        field id => normalised answer of this entry (questions a rule hides left out)
     * @param array $previous      field id => stored answer ([] for a new entry)
     * @param array $parentAnswers field id => answer of the entries above
     * @throws ValidationException
     */
    public function checkBlockClashes(array $values, object $formDef, array $previous, array $parentAnswers): void
    {
        $split = fn (string $v) => array_values(array_filter(array_map('trim', explode('|', $v)), fn ($e) => $e !== ''));
        foreach ($this->blockClashConfigs((int) $formDef->tournament_id) as $cfg) {
            $id = $cfg['eventsFieldId'];
            if (!array_key_exists($id, $values)) {
                continue;
            }
            $events = $split((string) $values[$id]);
            if (array_key_exists($id, $previous)) {
                $before = $split((string) $previous[$id]);
                sort($before);
                $now = $events;
                sort($now);
                if ($before === $now) {
                    continue;
                }
            }
            $team = (new TeamKeys($this->db))->of((int) $cfg['teamFieldId'], (string) ($parentAnswers[$cfg['teamFieldId']] ?? $values[$cfg['teamFieldId']] ?? ''));
            $clashes = BlockClash::find(BlockClash::blocksFor($cfg['blockEvents'], $team), $events);
            if ($clashes) {
                throw new ValidationException(BlockClash::message($clashes, Text::sprintf('COM_REGFORMS_TEAM_N', $team)));
            }
        }
    }

    /**
     * Block-event clashes of stored entries (N8 refuses new ones; entries stored before, or whose team's block slots
     * moved since, keep theirs): entry id => clashes (BlockClash::find(), each with 'team'). Entries without one are
     * left out. Two queries per schedule configuration with block events.
     *
     * @return array<int, array<int, array{first: string, firstStart: string, second: string, secondStart: string, team: string}>>
     */
    public function blockClashesOfTournament(int $tournamentId): array
    {
        $db = $this->db;
        $split = fn (string $v) => array_values(array_filter(array_map('trim', explode('|', $v)), fn ($e) => $e !== ''));
        $out = [];
        foreach ($this->blockClashConfigs($tournamentId) as $cfg) {
            $rows = $db->setQuery($db->getQuery(true)
                ->select(['s.id', 's.parent_submission_id', 'v.value'])
                ->from($db->quoteName('#__regforms_submission_values', 'v'))
                ->join('INNER', $db->quoteName('#__regforms_submissions', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('v.submission_id'))
                ->where($db->quoteName('s.tournament_id') . ' = ' . $tournamentId)
                ->where($db->quoteName('v.field_id') . ' = ' . (int) $cfg['eventsFieldId']))->loadObjectList() ?: [];
            if (!$rows || !$cfg['teamFieldId']) {
                continue;
            }
            // The team number: the entry's own answer (events and team on one form) or its parent's
            $ids = array_unique(array_merge(array_map(fn ($r) => (int) $r->id, $rows), array_map(fn ($r) => (int) $r->parent_submission_id, $rows)));
            $teams = [];
            $keys = new TeamKeys($db);
            foreach ($db->setQuery($db->getQuery(true)
                ->select(['submission_id', 'value'])
                ->from($db->quoteName('#__regforms_submission_values'))
                ->where($db->quoteName('field_id') . ' = ' . (int) $cfg['teamFieldId'])
                ->whereIn($db->quoteName('submission_id'), array_values(array_filter($ids))))->loadObjectList() ?: [] as $t) {
                $teams[(int) $t->submission_id] = $keys->of((int) $cfg['teamFieldId'], (string) $t->value);
            }
            foreach ($rows as $r) {
                $team = $teams[(int) $r->id] ?? $teams[(int) $r->parent_submission_id] ?? '';
                if ($team === '') {
                    continue;
                }
                foreach (BlockClash::find(BlockClash::blocksFor($cfg['blockEvents'], $team), $split((string) $r->value)) as $c) {
                    $out[(int) $r->id][] = $c + ['team' => $team];
                }
            }
        }

        return $out;
    }

    /**
     * Schedule conflicts of stored entries as they stand today (the admin's flags, U10): entry id => conflicts
     * (ScheduleConflicts::find(), each with 'text'); entries without a conflict are left out. A few queries per form.
     *
     * @param int[] $entryIds
     */
    public function conflictsOfEntries(array $entryIds): array
    {
        $db = $this->db;
        $entryIds = array_values(array_unique(array_filter(array_map('intval', $entryIds))));
        $byForm = [];
        foreach (array_chunk($entryIds, 1000) as $chunk) {
            foreach ($db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'form_definition_id', 'parent_submission_id']))
                ->from($db->quoteName('#__regforms_submissions'))
                ->whereIn($db->quoteName('id'), $chunk))->loadObjectList() ?: [] as $row) {
                $byForm[(int) $row->form_definition_id][(int) $row->id] = (int) $row->parent_submission_id;
            }
        }

        $out = [];
        foreach ($byForm as $formId => $entries) {
            $formDef = $db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'schedule_config']))
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('id') . ' = ' . $formId))->loadObject();
            $config = self::scheduleConfigOf($formDef);
            $fieldDefs = [];
            foreach ($db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'label', 'field_type', 'field_config']))
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . $formId)
                ->where($db->quoteName('field_type') . ' = ' . $db->quote('SCHEDULE'))
                ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadObjectList() ?: [] as $f) {
                $f->config = json_decode((string) $f->field_config, true) ?: [];
                $fieldDefs[(int) $f->id] = $f;
            }
            $fields = self::conflictFields($fieldDefs);
            if (!$config || !$fields) {
                continue;
            }

            $picks = [];
            foreach (array_chunk(array_keys($entries), 1000) as $chunk) {
                foreach ($db->setQuery($db->getQuery(true)
                    ->select($db->quoteName(['submission_id', 'field_id', 'value']))
                    ->from($db->quoteName('#__regforms_submission_values'))
                    ->whereIn($db->quoteName('submission_id'), $chunk)
                    ->whereIn($db->quoteName('field_id'), array_keys($fields)))->loadObjectList() ?: [] as $row) {
                    $picks[(int) $row->submission_id][(int) $row->field_id] = ScheduleConflicts::picks((string) $row->value);
                }
            }
            $teams = $this->teamContexts(array_filter(array_values($entries)), $config);
            $single = ($config['variant'] ?? 'single_select') === 'single_select';
            foreach ($entries as $id => $parentId) {
                if (!$parentId || !isset($picks[$id])) {
                    continue;
                }
                $found = ScheduleConflicts::find($fields, $picks[$id], $teams[$parentId]['students'], $teams[$parentId]['blocks'], $single);
                foreach ($found as $c) {
                    $out[$id][] = $c + ['text' => ScheduleConflicts::describe($c, $fields)];
                }
            }
        }

        return $out;
    }

    /** conflictsOfEntries() of every entry of a tournament's forms that have schedule questions. */
    public function conflictsOfTournament(int $tournamentId): array
    {
        $db = $this->db;
        $ids = $db->setQuery($db->getQuery(true)
            ->select('DISTINCT s.id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'f')
                . ' ON ' . $db->quoteName('f.form_definition_id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.tournament_id') . ' = ' . $tournamentId)
            ->where($db->quoteName('f.field_type') . ' = ' . $db->quote('SCHEDULE')))->loadColumn() ?: [];

        return $this->conflictsOfEntries($ids);
    }

    /**
     * A form's SCHEDULE questions as ScheduleConflicts::find() reads them, in form order.
     *
     * @param object[] $fieldDefs id => field (config decoded, SubmissionValidator::getFields())
     */
    public static function conflictFields(array $fieldDefs): array
    {
        $out = [];
        foreach ($fieldDefs as $id => $f) {
            if ($f->field_type !== 'SCHEDULE') {
                continue;
            }
            $out[(int) $id] = [
                'label' => (string) $f->label,
                'fullName' => (string) ($f->config['fullName'] ?? ''),
                'length' => (int) ($f->config['length'] ?? 0),
                'allow' => !empty($f->config['allowConflicts']),
            ];
        }

        return $out;
    }

    /**
     * Validate SCHEDULE answers of one section.
     *
     * single_select: at most one slot, state "selected", per-slot capacity enforced (0 = unlimited).
     * availability:  any number of slots with an availability state; capacity does not apply.
     *
     * @param array    $values               fieldId => stored value (already normalised)
     * @param object   $formDef              The section's form definition (carries schedule_config)
     * @param int|null $excludeSubmissionId  Submission being edited (its own selection is not counted)
     * @param array    $previousValues       fieldId => value stored for the edited submission; slots it
     *                                       already holds are not re-checked against capacity or for conflicts
     * @param int|null $parentSubmissionId   The team entry above (conflicts are checked when given)
     * @param string[]|null $accepted        Conflicts the submitter confirmed ("fieldId|time" picks); null: every
     *                                       allowed conflict counts as confirmed (an admin's import)
     * @param string[]|null $acceptedPairs   Pair-rule breaks the submitter confirmed (PairCheck::check(); null as above)
     */
    public function validateScheduleSelection(array $values, object $formDef, array $fieldDefs, ?int $excludeSubmissionId, array $previousValues = [], ?int $parentSubmissionId = null, ?array $accepted = [], ?array $acceptedPairs = []): void
    {
        $variant = self::scheduleConfigOf($formDef)['variant'] ?? 'single_select';
        $allowedStates = self::VARIANT_STATES[$variant] ?? self::VARIANT_STATES['single_select'];

        foreach ($values as $fieldId => $answer) {
            $fieldDef = $fieldDefs[$fieldId] ?? null;
            if (!$fieldDef || $fieldDef->field_type !== 'SCHEDULE') {
                continue;
            }

            $answer = trim($answer);
            if ($answer === '' || $answer === self::NOT_PARTICIPATING) {
                continue;
            }

            $timeslotCapacity = [];
            foreach (($fieldDef->config['timeslots'] ?? []) as $ts) {
                $timeslotCapacity[$this->fullStartTime($ts)] = (int) ($ts['capacity'] ?? 1);
            }

            $parts = array_map('trim', explode('|', $answer));
            if ($variant === 'single_select' && count($parts) > 1) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_SCHED_ONE_SLOT', $fieldDef->label));
            }

            $alreadyHeld = array_keys(self::tallySlotValues([(string) ($previousValues[$fieldId] ?? '')]));

            $counts = null;
            foreach ($parts as $part) {
                $colonPos = strrpos($part, ':');
                if ($colonPos === false) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_SCHED_BAD_SELECTION', $fieldDef->label));
                }
                $slot = trim(substr($part, 0, $colonPos));
                $state = trim(substr($part, $colonPos + 1));

                if (!isset($timeslotCapacity[$slot])) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_SCHED_BAD_SLOT', $fieldDef->label, $slot));
                }
                if (!in_array($state, $allowedStates, true)) {
                    throw new ValidationException(Text::sprintf('COM_REGFORMS_SCHED_BAD_STATE', $fieldDef->label, $slot));
                }

                $capacity = $variant === 'availability' ? 0 : $timeslotCapacity[$slot];
                if ($capacity > 0 && !in_array($slot, $alreadyHeld, true)) {
                    $counts ??= $this->getScheduleSlotUsageCounts((int) $fieldId, $excludeSubmissionId);
                    if (($counts[$slot] ?? 0) >= $capacity) {
                        throw new ValidationException(
                            Text::sprintf('COM_REGFORMS_SCHED_SLOT_FULL', $slot)
                        );
                    }
                }
            }
        }

        if ($parentSubmissionId) {
            $this->checkConflicts($values, $formDef, $fieldDefs, $parentSubmissionId, $previousValues, $accepted);
            (new PairCheck($this->db))->check($values, $formDef, $fieldDefs, $parentSubmissionId, $previousValues, $acceptedPairs);
        }
    }

    /**
     * Conflicts (U10): a new pick may not overlap a student's block event or another question's pick, unless its
     * question allows conflicts and the submitter confirmed it. Picks stored before are not checked again (as for
     * capacity): a later change elsewhere (a student's events) must not lock the family out of their edit.
     */
    private function checkConflicts(array $values, object $formDef, array $fieldDefs, int $parentSubmissionId, array $previousValues, ?array $accepted): void
    {
        $fields = self::conflictFields($fieldDefs);
        $picks = [];
        $changed = [];
        foreach ($fields as $id => $_) {
            $picks[$id] = ScheduleConflicts::picks((string) ($values[$id] ?? ''));
            foreach (array_diff($picks[$id], ScheduleConflicts::picks((string) ($previousValues[$id] ?? ''))) as $slot) {
                $changed[$id . '|' . $slot] = true;
            }
        }
        if (!$changed) {
            return;
        }

        $config = self::scheduleConfigOf($formDef);
        $team = $this->teamContext($parentSubmissionId, $config);
        $single = ($config['variant'] ?? 'single_select') === 'single_select';
        foreach (ScheduleConflicts::find($fields, $picks, $team['students'], $team['blocks'], $single) as $c) {
            $keys = ScheduleConflicts::keys($c);
            if (!array_intersect_key($changed, array_flip($keys))) {
                continue;
            }
            if (!$c['allowed']) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_SCHED_CONFLICT_REFUSED', ScheduleConflicts::describe($c, $fields)));
            }
            if ($accepted !== null && !array_intersect($keys, $accepted)) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_SCHED_CONFLICT_UNCONFIRMED', ScheduleConflicts::describe($c, $fields)));
            }
        }
    }

    /** The confirmed conflicts a public request posts: "fieldId|time" strings (at most 200). @return string[] */
    public static function acceptedFrom(array $data): array
    {
        $list = $data['accepted_conflicts'] ?? [];
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($k) => is_string($k) ? substr($k, 0, 100) : '', array_slice($list, 0, 200)), 'strlen'));
    }

    private function loadSubmission(string $uuid): ?object
    {
        $db = $this->db;

        return $db->setQuery(
            $db->getQuery(true)
                ->select(['id', 'form_definition_id', 'parent_submission_id', 'tournament_id'])
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('uuid') . ' = ' . $db->quote($uuid))
        )->loadObject() ?: null;
    }
}
