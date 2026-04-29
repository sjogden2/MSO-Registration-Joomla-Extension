<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Component\Regforms\Administrator\Service\ScheduleSolver;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;

/**
 * Builds the solver input from tournament state, runs the solver, and
 * applies the proposed schedule to submission_values on demand.
 */
class SchedulesolverModel extends BaseDatabaseModel
{
    /**
     * Return everything the view needs to render the table, including the
     * solver result.
     *
     * @return array{
     *   tournament: object,
     *   selfScheduleFormDef: object|null,
     *   events: array,
     *   teams: array,
     *   solverResult: array,
     *   warnings: string[],
     *   existingAssignments: array<string, array<string, string>>,
     * }
     */
    public function buildReport(int $tournamentId): array
    {
        $db = $this->getDatabase();

        $tournament = $this->loadTournament($tournamentId);
        if (!$tournament) {
            throw new \RuntimeException('Tournament not found.');
        }

        $selfScheduleForm = $this->findSelfScheduleForm($tournamentId);

        $warnings = [];
        if (!$selfScheduleForm) {
            return [
                'tournament' => $tournament,
                'selfScheduleFormDef' => null,
                'events' => [],
                'teams' => [],
                'solverResult' => $this->emptyResult(),
                'warnings' => ['No self-schedule linked form is configured on this tournament.'],
                'existingAssignments' => [],
            ];
        }

        $schedConfig = $this->decodeScheduleConfig($selfScheduleForm);

        if (($schedConfig['variant'] ?? 'single_select') !== 'single_select') {
            $warnings[] = 'Solver only supports single-select schedule variants. No proposal generated.';
            return [
                'tournament' => $tournament,
                'selfScheduleFormDef' => $selfScheduleForm,
                'events' => [],
                'teams' => [],
                'solverResult' => $this->emptyResult(),
                'warnings' => $warnings,
                'existingAssignments' => [],
            ];
        }

        $validator = new ScheduleValidator($db);

        // Load all SCHEDULE fields on the self-schedule form + build normalized event defs.
        // Events are keyed by field id (as a string) so two SCHEDULE fields sharing a
        // fullName (multi-phase events) get their own row without colliding. The
        // fullName is kept as an attribute for student-participation matching and
        // pairing-requirement matching.
        $scheduleFields = $this->loadScheduleFields((int) $selfScheduleForm->id);
        $events = [];          // eventKey (= fieldId) => { ..., fullName, fieldId, label }
        $eventFieldIds = [];   // eventKey => fieldId
        foreach ($scheduleFields as $sf) {
            $config = $sf->field_config ? json_decode($sf->field_config, true) : [];
            $fullName = $config['fullName'] ?? '';
            if ($fullName === '') continue;

            $length = (int) ($config['length'] ?? 0);
            $passing = (int) ($config['passingTime'] ?? 0);

            $slots = [];
            foreach (($config['timeslots'] ?? []) as $ts) {
                $startTime = $validator->fullStartTime($ts);
                if ($startTime === '') continue;
                $startMin = $validator->parseScheduleTime($startTime);
                $slots[] = [
                    'startTime' => $startTime,
                    'startMin' => $startMin,
                    'endMin' => $startMin + $length,
                    'capacity' => (int) ($ts['capacity'] ?? 0),
                ];
            }

            $eventKey = (string) $sf->id;
            $events[$eventKey] = [
                'key' => $eventKey,
                'fullName' => $fullName,
                'label' => $sf->label ?? $fullName,
                'abbreviation' => $config['abbreviation'] ?? '',
                'length' => $length,
                'passingTime' => $passing,
                'timeslots' => $slots,
                'fieldId' => (int) $sf->id,
                'required' => !empty($sf->required),
            ];
            $eventFieldIds[$eventKey] = (int) $sf->id;
        }

        // Locate parent-root form to enumerate teams.
        $rootForm = $this->findRootFormForLinked($selfScheduleForm);
        if (!$rootForm) {
            $warnings[] = 'Could not locate the root (team) form for this self-schedule form.';
            return [
                'tournament' => $tournament,
                'selfScheduleFormDef' => $selfScheduleForm,
                'events' => $events,
                'teams' => [],
                'solverResult' => $this->emptyResult(),
                'warnings' => $warnings,
                'existingAssignments' => [],
            ];
        }

        $fieldRefs = $schedConfig['fieldRefs'] ?? [];
        $teamNumberFieldId = (int) ($fieldRefs['teamNumberFieldId'] ?? 0);
        $studentNameFieldId = (int) ($fieldRefs['studentNameFieldId'] ?? 0);
        $studentEventsFieldId = (int) ($fieldRefs['studentEventsFieldId'] ?? 0);

        if (!$teamNumberFieldId || !$studentNameFieldId || !$studentEventsFieldId) {
            $warnings[] = 'Schedule field references (team/student/events) are not fully configured.';
        }

        // Build per-team structure.
        $teamsRaw = $this->loadRootSubmissions($tournamentId, (int) $rootForm->id);
        $teams = [];
        $duplicateTeamNumbers = [];
        $seen = [];

        foreach ($teamsRaw as $teamSub) {
            $teamNumber = $teamNumberFieldId
                ? (string) $this->loadValue((int) $teamSub->id, $teamNumberFieldId)
                : '';
            $teamNumber = trim($teamNumber);
            if ($teamNumber === '') continue;

            if (isset($seen[$teamNumber])) {
                $duplicateTeamNumbers[$teamNumber] = true;
                continue;
            }
            $seen[$teamNumber] = true;

            $students = $this->loadTeamStudents((int) $teamSub->id, $studentNameFieldId, $studentEventsFieldId);

            $teams[$teamNumber] = [
                'teamNumber' => $teamNumber,
                'rootSubmissionId' => (int) $teamSub->id,
                'selfScheduleSubmissionId' => $this->findSelfScheduleSubmissionId((int) $teamSub->id, (int) $selfScheduleForm->id),
                'students' => $students,
            ];
        }

        if (!empty($duplicateTeamNumbers)) {
            $warnings[] = 'Duplicate team numbers detected (skipped from solver): ' . implode(', ', array_keys($duplicateTeamNumbers));
        }

        // Block events → per-team blocked intervals.
        $blockEvents = $schedConfig['blockEvents'] ?? [];
        $blockedByTeam = [];
        foreach ($teams as $teamNumber => $_) {
            $blockedByTeam[$teamNumber] = [];
        }
        foreach ($blockEvents as $be) {
            $beFullName = (string) ($be['fullName'] ?? '');
            $beLength = (int) ($be['length'] ?? 0);
            $bePassing = (int) ($be['passingTime'] ?? 0);
            foreach (($be['timeslots'] ?? []) as $ts) {
                $raw = trim((string) ($ts['teams'] ?? ''));
                if ($raw === '') continue;
                $teamNums = array_map('trim', explode(',', $raw));
                $startTime = $validator->fullStartTime($ts);
                if ($startTime === '') continue;
                $startMin = $validator->parseScheduleTime($startTime);
                $endMin = $startMin + $beLength;
                foreach ($teamNums as $tn) {
                    if (!isset($blockedByTeam[$tn])) continue;
                    $blockedByTeam[$tn][] = [
                        'start' => $startMin,
                        'end' => $endMin,
                        'passingStart' => $startMin - $bePassing,
                        'passingEnd' => $endMin + $bePassing,
                        'eventFullName' => $beFullName,
                    ];
                }
            }
        }

        // Solver config.
        $solverConf = $schedConfig['solverConfig'] ?? [];
        $cutoffs = [];
        foreach (($solverConf['teamCutoffs'] ?? []) as $c) {
            $max = (int) ($c['maxTeamNumber'] ?? 0);
            $latestStr = (string) ($c['latestStartTime'] ?? '');
            if ($max <= 0 || $latestStr === '') continue;
            $latestMin = $validator->parseScheduleTime($latestStr);
            $cutoffs[] = ['maxTeamNumber' => $max, 'latestStartMin' => $latestMin];
        }

        $pairings = [];
        foreach (($solverConf['pairings'] ?? []) as $p) {
            $a = trim((string) ($p['teamA'] ?? ''));
            $b = trim((string) ($p['teamB'] ?? ''));
            if ($a === '' || $b === '' || $a === $b) continue;
            $pairings[] = [$a, $b];
        }

        $pairingRequiredEvents = [];
        $knownEventNames = [];
        foreach ($events as $ev) {
            $knownEventNames[$ev['fullName']] = true;
        }
        foreach (($solverConf['pairingRequiredEvents'] ?? []) as $evName) {
            $name = trim((string) $evName);
            if ($name !== '' && isset($knownEventNames[$name])) {
                $pairingRequiredEvents[] = $name;
            } elseif ($name !== '') {
                $warnings[] = "Pairing required-event '$name' is not a known self-schedule event.";
            }
        }

        foreach ($pairings as $p) {
            foreach ($p as $tn) {
                if (!isset($teams[$tn])) {
                    $warnings[] = "Pairing references team '$tn' which has no root submission.";
                    break;
                }
            }
        }

        // Run solver.
        $solverInput = [
            'events' => $events,
            'teams' => $teams,
            'blockedIntervalsByTeam' => $blockedByTeam,
            'cutoffs' => $cutoffs,
            'pairings' => $pairings,
            'pairingRequiredEvents' => $pairingRequiredEvents,
        ];

        $solver = new ScheduleSolver();
        $result = $solver->solve($solverInput);

        // Merge any solver-level pairing warnings.
        foreach (($result['pairingWarnings'] ?? []) as $w) {
            $warnings[] = $w;
        }

        // Load existing assignments so the view can render diff annotations.
        $existingAssignments = $this->loadExistingAssignments(array_column($teams, 'rootSubmissionId'), $eventFieldIds, (int) $selfScheduleForm->id, $teams);

        return [
            'tournament' => $tournament,
            'selfScheduleFormDef' => $selfScheduleForm,
            'events' => $events,
            'teams' => $teams,
            'solverResult' => $result,
            'warnings' => $warnings,
            'existingAssignments' => $existingAssignments,
            'solverConfig' => $solverConf,
            'eventFieldIds' => $eventFieldIds,
            'variant' => $schedConfig['variant'] ?? 'single_select',
        ];
    }

    /**
     * Apply the last-computed proposal to each team's self-schedule submission.
     * Re-runs the solver for freshness and safety.
     */
    public function applyProposal(int $tournamentId): array
    {
        $report = $this->buildReport($tournamentId);
        $result = $report['solverResult'];
        $selfScheduleForm = $report['selfScheduleFormDef'];
        $eventFieldIds = $report['eventFieldIds'] ?? [];
        $variant = $report['variant'] ?? 'single_select';

        if (!$selfScheduleForm) {
            throw new \RuntimeException('No self-schedule form on this tournament.');
        }

        $db = $this->getDatabase();
        $written = 0;
        $skipped = 0;
        $created = 0;

        $db->transactionStart();
        try {
            foreach ($result['proposals'] as $teamNumber => $byEvent) {
                if (!isset($report['teams'][$teamNumber])) {
                    $skipped += count(array_filter($byEvent, fn ($v) => $v !== null));
                    continue;
                }
                $team = $report['teams'][$teamNumber];
                $submissionId = $team['selfScheduleSubmissionId'];

                if (!$submissionId) {
                    $submissionId = $this->createSelfScheduleSubmission(
                        (int) $team['rootSubmissionId'],
                        (int) $selfScheduleForm->id,
                        $tournamentId
                    );
                    $created++;
                }

                foreach ($byEvent as $evKey => $timeslot) {
                    if ($timeslot === null) continue;
                    $fieldId = $eventFieldIds[$evKey] ?? 0;
                    if (!$fieldId) { $skipped++; continue; }

                    // Schedule values are stored as "HH:MM:state" (or "Day HH:MM:state").
                    // For single_select the selected state is literally "selected".
                    $storedValue = $variant === 'single_select'
                        ? $timeslot . ':selected'
                        : $timeslot;

                    $this->upsertSubmissionValue($submissionId, $fieldId, $storedValue);
                    $written++;
                }

                // Set events with no participating students to 'will not participate'.
                // These are events that exist in the form but no student selected them.
                foreach ($eventFieldIds as $evKey => $fieldId) {
                    // Get the event's fullName to match against student selections
                    $eventFullName = $report['events'][$evKey]['fullName'] ?? '';
                    
                    // Check if this event has any participating students for this team
                    $hasParticipatingStudent = false;
                    foreach ($team['students'] as $student) {
                        if (in_array($eventFullName, $student['events'] ?? [], true)) {
                            $hasParticipatingStudent = true;
                            break;
                        }
                    }

                    // If no participating students, set to 'will not participate'
                    if (!$hasParticipatingStudent) {
                        $this->upsertSubmissionValue($submissionId, $fieldId, 'Will not participate');
                    }
                }

                // Set infeasible events to empty string.
                // These are events that the solver could not place due to conflicts.
                if (isset($result['conflicts'][$teamNumber])) {
                    foreach ($result['conflicts'][$teamNumber] as $evKey => $reason) {
                        $fieldId = $eventFieldIds[$evKey] ?? 0;
                        if ($fieldId) {
                            $this->upsertSubmissionValue($submissionId, $fieldId, '');
                        }
                    }
                }

                // Mark submission edited.
                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__regforms_submissions'))
                    ->set($db->quoteName('status') . ' = ' . $db->quote('edited'))
                    ->set($db->quoteName('modified') . ' = ' . $db->quote(Factory::getDate()->toSql()))
                    ->where($db->quoteName('id') . ' = ' . (int) $submissionId);
                $db->setQuery($query)->execute();
            }

            $db->transactionCommit();
        } catch (\Exception $e) {
            $db->transactionRollback();
            throw $e;
        }

        return [
            'written' => $written,
            'skipped' => $skipped,
            'created' => $created,
            'status' => $result['status'],
            'cellsInfeasible' => $result['stats']['cellsInfeasible'] ?? 0,
        ];
    }

    // ──────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────

    public function getTournamentSummaries(): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id, title, slug, status, created')
            ->from($db->quoteName('#__regforms_tournaments'))
            ->order($db->quoteName('created') . ' DESC');
        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    private function loadTournament(int $id): ?object
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . (int) $id);
        return $db->setQuery($query)->loadObject() ?: null;
    }

    private function findSelfScheduleForm(int $tournamentId): ?object
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->where($db->quoteName('schedule_config') . ' IS NOT NULL')
            ->order($db->quoteName('sort_order') . ' ASC');
        $rows = $db->setQuery($query)->loadObjectList() ?: [];
        foreach ($rows as $r) {
            $decoded = is_string($r->schedule_config) ? json_decode($r->schedule_config, true) : $r->schedule_config;
            if (is_array($decoded) && !empty($decoded)) {
                return $r;
            }
        }
        return null;
    }

    private function decodeScheduleConfig(object $formDef): array
    {
        $raw = $formDef->schedule_config ?? null;
        if (!$raw) return [];
        return is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw;
    }

    private function loadScheduleFields(int $formDefId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDefId)
            ->where($db->quoteName('field_type') . ' = ' . $db->quote('SCHEDULE'))
            ->order($db->quoteName('sort_order') . ' ASC');
        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    private function findRootFormForLinked(object $linkedForm): ?object
    {
        $db = $this->getDatabase();
        // Walk up parent_form_id until we find the root.
        $current = $linkedForm;
        $safety = 10;
        while ($safety-- > 0) {
            if (!$current->parent_form_id) {
                return $current->relationship_type === 'root' ? $current : null;
            }
            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('id') . ' = ' . (int) $current->parent_form_id);
            $parent = $db->setQuery($query)->loadObject();
            if (!$parent) return null;
            $current = $parent;
        }
        return null;
    }

    private function loadRootSubmissions(int $tournamentId, int $rootFormDefId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id, uuid, created')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $rootFormDefId)
            ->where($db->quoteName('parent_submission_id') . ' IS NULL')
            ->order($db->quoteName('created') . ' ASC');
        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    private function loadValue(int $submissionId, int $fieldId): string
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('value'))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('submission_id') . ' = ' . (int) $submissionId)
            ->where($db->quoteName('field_id') . ' = ' . (int) $fieldId);
        $v = $db->setQuery($query)->loadResult();
        return $v === null ? '' : (string) $v;
    }

    private function loadTeamStudents(int $teamSubmissionId, int $nameFieldId, int $eventsFieldId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('s.id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd')
                . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.parent_submission_id') . ' = ' . (int) $teamSubmissionId)
            ->where($db->quoteName('fd.relationship_type') . ' = ' . $db->quote('sub_form'));
        $ids = $db->setQuery($query)->loadColumn() ?: [];

        $students = [];
        foreach ($ids as $sid) {
            $sid = (int) $sid;
            $name = $nameFieldId ? $this->loadValue($sid, $nameFieldId) : '';
            $eventsStr = $eventsFieldId ? $this->loadValue($sid, $eventsFieldId) : '';
            $evList = $eventsStr ? array_values(array_filter(array_map('trim', explode('|', $eventsStr)))) : [];
            $students[] = [
                'submissionId' => $sid,
                'name' => $name !== '' ? $name : ('Student ' . $sid),
                'events' => $evList,
            ];
        }
        return $students;
    }

    private function findSelfScheduleSubmissionId(int $rootSubmissionId, int $selfScheduleFormDefId): ?int
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('parent_submission_id') . ' = ' . (int) $rootSubmissionId)
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $selfScheduleFormDefId)
            ->order($db->quoteName('created') . ' DESC');
        $id = $db->setQuery($query, 0, 1)->loadResult();
        return $id ? (int) $id : null;
    }

    private function loadExistingAssignments(array $rootSubmissionIds, array $eventFieldIds, int $selfScheduleFormDefId, array $teamsByNumber): array
    {
        $existing = [];
        if (empty($eventFieldIds)) return $existing;

        foreach ($teamsByNumber as $teamNumber => $team) {
            $subId = $team['selfScheduleSubmissionId'] ?? null;
            if (!$subId) continue;
            foreach ($eventFieldIds as $evKey => $fieldId) {
                $val = $this->loadValue((int) $subId, (int) $fieldId);
                $val = $this->stripStateSuffix(trim($val));
                if ($val !== '') {
                    $existing[$teamNumber][$evKey] = $val;
                }
            }
        }
        return $existing;
    }

    private function createSelfScheduleSubmission(int $rootSubmissionId, int $selfScheduleFormDefId, int $tournamentId): int
    {
        $db = $this->getDatabase();
        $now = Factory::getDate()->toSql();
        $sub = (object) [
            'uuid' => $this->generateUuid(),
            'tournament_id' => $tournamentId,
            'form_definition_id' => $selfScheduleFormDefId,
            'parent_submission_id' => $rootSubmissionId,
            'status' => 'submitted',
            'submitted_by_email' => null,
            'created' => $now,
            'modified' => $now,
        ];
        $db->insertObject('#__regforms_submissions', $sub);
        return (int) $db->insertid();
    }

    private function upsertSubmissionValue(int $submissionId, int $fieldId, string $value): void
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('submission_id') . ' = ' . (int) $submissionId)
            ->where($db->quoteName('field_id') . ' = ' . (int) $fieldId);
        $existingId = $db->setQuery($query)->loadResult();

        if ($existingId) {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__regforms_submission_values'))
                ->set($db->quoteName('value') . ' = ' . $db->quote($value))
                ->where($db->quoteName('id') . ' = ' . (int) $existingId);
            $db->setQuery($query)->execute();
        } else {
            $obj = (object) [
                'submission_id' => $submissionId,
                'field_id' => $fieldId,
                'value' => $value,
            ];
            $db->insertObject('#__regforms_submission_values', $obj);
        }
    }

    /**
     * Strip a trailing ":state" suffix from a stored schedule value so it can be
     * compared against a solver proposal ("Mon 09:00" or "09:00"). Mirrors the
     * handling in ScheduleValidator::getScheduleSlotUsageCounts() — only strip
     * when the segment after the last colon is non-numeric, so bare "HH:MM"
     * values are left alone.
     */
    private function stripStateSuffix(string $value): string
    {
        if ($value === '') return $value;
        $colonPos = strrpos($value, ':');
        if ($colonPos === false) return $value;
        $tail = substr($value, $colonPos + 1);
        return ctype_digit($tail) ? $value : trim(substr($value, 0, $colonPos));
    }

    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    private function emptyResult(): array
    {
        return [
            'status' => 'solved',
            'proposals' => [],
            'conflicts' => [],
            'pairingWarnings' => [],
            'stats' => [
                'teamsTotal' => 0,
                'cellsAssigned' => 0,
                'cellsInfeasible' => 0,
                'elapsedMs' => 0,
                'timedOut' => false,
            ],
        ];
    }
}
