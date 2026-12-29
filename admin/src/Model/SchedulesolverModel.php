<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Component\Regforms\Administrator\Service\ScheduleEvents;
use Joomla\Component\Regforms\Administrator\Service\ScheduleSolver;
use Joomla\Component\Regforms\Administrator\Service\SolverConfig;
use Joomla\Component\Regforms\Administrator\Service\SolverPins;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\PairConfig;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Component\Regforms\Site\Service\SharedSlots;
use Joomla\Component\Regforms\Site\Service\ShowRules;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Component\Regforms\Site\Service\TeamKeys;
use Joomla\Component\Regforms\Site\Service\TeamList;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Component\Regforms\Site\Service\TournamentMutex;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;
use Joomla\Component\Regforms\Site\Service\ValueWriter;

/**
 * Builds the solver input from a tournament's entries, runs the solver, and writes the proposal into the
 * teams' self-schedule entries on Apply (tech_docs/ADMIN.md, "Schedule Solver").
 *
 * Teams are the root entries, identified by the Team Number Field (TeamList::key: "012" = "12"); test entries
 * count only while the tournament is a draft. The proposal covers one self-schedule form (single-select).
 * The public readers (schedule forms, root form, team entries, show rules) are also the Schedule report's
 * (SchedulereportModel), so both pages see the same teams.
 */
class SchedulesolverModel extends BaseDatabaseModel
{
    /** Apply refused because the proposal is not the one the admin reviewed. */
    public const CHANGED = 'The proposal you reviewed is no longer current (entries or the schedule changed since the page was opened, or it was opened in another session). Nothing was written. Open the Schedule Solver again and review the new proposal.';

    /** Session key of the solved proposals (input hash => solver result), so Apply writes what was reviewed. */
    private const SESSION_KEY = 'com_regforms.schedulesolver.results';

    /** Solved proposals kept per admin session (each about 50 KB for 80 teams). */
    private const SESSION_KEEP = 3;

    /**
     * Everything the view needs: tournament, the schedule forms and the one solved, events, teams, the solver
     * result, warnings, stored values, pins and the apply plan. $keepOwn (U11 decision 20, off by default): each
     * team's own stored pick is kept, as a pin.
     */
    public function buildReport(int $tournamentId, int $formId = 0, bool $solve = true, bool $keepOwn = false): array
    {
        $db = $this->getDatabase();

        $tournament = $this->loadTournament($tournamentId);
        if (!$tournament) {
            throw new ValidationException('Tournament not found.');
        }

        // The form asked for, else the first single-select schedule form, else the first schedule form
        $scheduleForms = $this->findScheduleForms($tournamentId);
        $selfScheduleForm = null;
        foreach ($scheduleForms as $form) {
            if ($formId ? (int) $form->id === $formId : (ScheduleValidator::scheduleConfigOf($form)['variant'] ?? 'single_select') === 'single_select') {
                $selfScheduleForm = $form;
                break;
            }
        }
        $selfScheduleForm ??= $formId ? null : ($scheduleForms[0] ?? null);

        $report = [
            'tournament' => $tournament,
            'scheduleForms' => $scheduleForms,
            'selfScheduleFormDef' => $selfScheduleForm,
            'events' => [],
            'teams' => [],
            'solverResult' => $this->emptyResult(),
            'warnings' => [],
            'existingAssignments' => [],
            'existingValues' => [],
            'eventFieldIds' => [],
            'plan' => self::emptyPlan(),
            'blockers' => [],
            'blockClashes' => [],
            'pins' => [],              // U11: team => event key => [start, source (admin|own), userId, created]
            'keepOwn' => $keepOwn,
            'solverInput' => null,
            'lastApply' => null,       // U11: the form's last Apply (the Reminders page lists the teams it changed)
        ];
        if (!$selfScheduleForm) {
            $report['warnings'][] = $formId ? 'That form is not a schedule form of this tournament.' : 'This tournament has no form with a schedule configuration.';
            return $report;
        }

        $schedConfig = ScheduleValidator::scheduleConfigOf($selfScheduleForm);
        if (($schedConfig['variant'] ?? 'single_select') !== 'single_select') {
            $report['warnings'][] = 'The solver only proposes single-timeslot schedules; "' . $selfScheduleForm->title . '" uses availability marking.';
            return $report;
        }

        $validator = new ScheduleValidator($db);
        $eventsField = ScheduleEvents::eventsField($db, $schedConfig);
        $choices = $eventsField ? array_map('trim', $eventsField['options']) : null;

        // Events are keyed by field id, so SCHEDULE fields sharing a full name (multi-phase events) stay
        // separate; the full name is what students' answers are matched on.
        $events = [];
        $eventFieldIds = [];
        $sharedGroups = [];   // event key => the questions whose picks share its places (SharedSlots)
        $problems = [];   // why the proposal must not be applied (blockers())
        foreach ($this->loadScheduleFields((int) $selfScheduleForm->id) as $sf) {
            $config = $sf->field_config ? json_decode($sf->field_config, true) : [];
            $fullName = trim((string) ($config['fullName'] ?? ''));
            if ($fullName === '') {
                $report['warnings'][] = 'Schedule field "' . $sf->label . '" has no event name, so it is left out.';
                continue;
            }
            if ($error = ScheduleEvents::passingTimeError($config['passingTime'] ?? 0, 'Schedule field "' . $sf->label . '"')) {
                $problems[] = $error;
            }
            if ($choices !== null && !in_array($fullName, $choices, true)) {
                $problems[] = 'Schedule field "' . $sf->label . '": its event "' . $fullName . '" is not a choice of the Student Events Field, so no student is matched to it.';
            }

            $length = (int) ($config['length'] ?? 0);
            $slots = [];
            $repeated = [];
            foreach (is_array($config['timeslots'] ?? null) ? $config['timeslots'] : [] as $ts) {
                $startTime = is_array($ts) ? $validator->fullStartTime($ts) : '';
                if ($startTime === '') continue;
                $startMin = $validator->parseScheduleTime($startTime);
                // One slot per start time, the last row's capacity: the site counts places by start time
                if (isset($slots[$startTime])) {
                    $repeated[$startTime] = true;
                }
                $slots[$startTime] = [
                    'startTime' => $startTime,
                    'startMin' => $startMin,
                    'endMin' => $startMin + $length,
                    'capacity' => (int) ($ts['capacity'] ?? 1),   // as the site reads it (ScheduleValidator)
                ];
            }
            foreach (array_keys($repeated) as $startTime) {
                $report['warnings'][] = $sf->label . ' lists ' . $startTime . ' more than once; it is one timeslot (capacity ' . $slots[$startTime]['capacity'] . ', as the site reads it).';
            }
            $slots = array_values($slots);

            $eventKey = (string) $sf->id;
            $events[$eventKey] = [
                'key' => $eventKey,
                'fullName' => $fullName,
                'label' => $sf->label ?? $fullName,
                'abbreviation' => $config['abbreviation'] ?? '',
                'length' => $length,
                'passingTime' => max(0, (int) ($config['passingTime'] ?? 0)),
                'timeslots' => $slots,
                'fieldId' => (int) $sf->id,
                'required' => !empty($sf->required),
                // U10: a clash with a block event or another event is a counted conflict, used only when needed
                'allowConflicts' => !empty($config['allowConflicts']),
            ];
            $eventFieldIds[$eventKey] = (int) $sf->id;
            $sharedGroups[$eventKey] = SharedSlots::group((int) $sf->id, $config);
        }
        $report['events'] = $events;
        $report['eventFieldIds'] = $eventFieldIds;
        $report['lastApply'] = (new SolverPins($db))->lastApply((int) $selfScheduleForm->id);

        $rootForm = $this->findRootFormForLinked($selfScheduleForm);
        if (!$rootForm) {
            $report['warnings'][] = 'Could not find the root (team) form above "' . $selfScheduleForm->title . '".';
            return $report;
        }

        $fieldRefs = $schedConfig['fieldRefs'] ?? [];
        $teamNumberFieldId = (int) ($fieldRefs['teamNumberFieldId'] ?? 0);
        $studentNameFieldId = (int) ($fieldRefs['studentNameFieldId'] ?? 0);
        $studentEventsFieldId = (int) ($fieldRefs['studentEventsFieldId'] ?? 0);
        if (!$teamNumberFieldId || !$studentEventsFieldId || !$eventsField || !$this->fieldExists($teamNumberFieldId)) {
            // Without them no team or student is matched, and Apply would mark every event "Will not participate"
            $problems[] = 'Set the Team Number and Student Events fields in the schedule configuration of "' . $selfScheduleForm->title . '" (one is not set, or its field was deleted).';
        }
        if (!$studentNameFieldId) {
            $report['warnings'][] = 'Set the Student Name field in the schedule configuration of "' . $selfScheduleForm->title . '"; students are shown by number until then.';
        }
        // Teams and their students are read from the team entry and its sub-form entries (loadTeamStudents)
        $formOf = fn (int $fieldId) => $fieldId ? $this->formOfField($fieldId) : null;
        if ($teamNumberFieldId && (!($f = $formOf($teamNumberFieldId)) || (int) $f->id !== (int) $rootForm->id)) {
            $problems[] = 'The Team Number field must be a field of the team form "' . $rootForm->title . '".';
        }
        if ($studentEventsFieldId && (!($f = $formOf($studentEventsFieldId)) || $f->relationship_type !== 'sub_form' || (int) $f->parent_form_id !== (int) $rootForm->id)) {
            $problems[] = 'The Student Events field must be a field of a sub-form of the team form "' . $rootForm->title . '" (the student entries).';
        }
        if ((int) $selfScheduleForm->parent_form_id !== (int) $rootForm->id) {
            $problems[] = 'The solver schedules forms linked directly to the team form; "' . $selfScheduleForm->title . '" is linked to another form.';
        }

        // Teams
        $teams = [];
        $duplicates = [];
        $withoutNumber = 0;
        $keys = new TeamKeys($db);
        $draft = $tournament->status === 'draft';
        foreach ($this->loadRootSubmissions($tournamentId, (int) $rootForm->id, $draft) as $teamSub) {
            $number = $teamNumberFieldId ? $keys->of($teamNumberFieldId, $this->loadValue((int) $teamSub->id, $teamNumberFieldId)) : '';
            if ($number === '') {
                $withoutNumber++;
                continue;
            }
            $key = TeamList::key($number);
            if (isset($teams[$key])) {
                $duplicates[$number] = true;
                continue;
            }
            $teams[$key] = [
                'teamNumber' => $number,
                'rootSubmissionId' => (int) $teamSub->id,
                'isTest' => (int) $teamSub->is_test,
                'selfScheduleSubmissionId' => $this->findSelfScheduleSubmissionId((int) $teamSub->id, (int) $selfScheduleForm->id),
                'students' => $this->loadTeamStudents((int) $teamSub->id, $studentNameFieldId, $studentEventsFieldId),
            ];
        }
        $this->markNotShown($teams, $tournamentId, $rootForm, $selfScheduleForm, $eventFieldIds);
        if ($withoutNumber) {
            $report['warnings'][] = $withoutNumber . ($withoutNumber === 1 ? ' team entry has' : ' team entries have') . ' no team number and ' . ($withoutNumber === 1 ? 'is' : 'are') . ' left out.';
        }
        if ($duplicates) {
            $report['warnings'][] = 'Team numbers entered more than once (only the first entry is scheduled): ' . implode(', ', array_keys($duplicates)) . '.';
        }

        // Places held by entries the solver does not schedule (test entries in a live tournament, teams without a
        // number or entered twice): the site counts every stored pick against capacity, so those places are taken. A
        // slot with none left stays in the input, marked full: the search skips it, a pin may still be there (U11).
        $scheduledEntries = array_filter(array_column($teams, 'selfScheduleSubmissionId'));
        foreach ($events as $evKey => &$ev) {
            $held = $this->heldCounts($sharedGroups[$evKey], $scheduledEntries);
            foreach ($ev['timeslots'] as &$ts) {
                $taken = $held[$ts['startTime']] ?? 0;
                if ($ts['capacity'] > 0 && $taken > 0) {
                    $report['warnings'][] = $ev['label'] . ' at ' . $ts['startTime'] . ': ' . min($taken, $ts['capacity']) . ' of ' . $ts['capacity']
                        . ' places taken by entries the solver does not schedule (test entries, teams without a number or entered twice, a team\'s older self-schedule entries'
                        . (count($sharedGroups[$evKey]) > 1 ? ', the entries of the forms it shares its timeslots with' : '') . ').';
                    if ($taken >= $ts['capacity']) {
                        $ts['full'] = true;   // a capacity of 0 would mean unlimited to the solver
                    } else {
                        $ts['capacity'] -= $taken;
                    }
                }
            }
            unset($ts);
            $ev['allSlotsFull'] = $ev['timeslots'] && !array_filter($ev['timeslots'], fn ($ts) => empty($ts['full']));
        }
        unset($ev);
        $report['events'] = $events;

        // Block events: the teams of each timeslot (ranges expanded)
        foreach (ScheduleEvents::blockEventPassingErrors(is_array($schedConfig['blockEvents'] ?? null) ? $schedConfig['blockEvents'] : []) as $error) {
            $problems[] = $error;
        }
        $blockedByTeam = [];
        foreach (array_keys($teams) as $key) {
            $blockedByTeam[(string) $key] = [];
        }
        foreach (($schedConfig['blockEvents'] ?? []) as $be) {
            $beLength = (int) ($be['length'] ?? 0);
            $bePassing = max(0, (int) ($be['passingTime'] ?? 0));
            foreach (($be['timeslots'] ?? []) as $ts) {
                $startTime = $validator->fullStartTime($ts);
                if ($startTime === '') continue;
                $startMin = $validator->parseScheduleTime($startTime);
                foreach (TeamList::expand((string) ($ts['teams'] ?? '')) as $team) {
                    $key = TeamList::key($team);
                    if (!isset($blockedByTeam[$key])) continue;
                    $blockedByTeam[$key][] = [
                        'start' => $startMin,
                        'end' => $startMin + $beLength,
                        'passingTime' => $bePassing,
                        'eventFullName' => trim((string) ($be['fullName'] ?? '')),
                        'startTime' => $startTime,
                    ];
                }
            }
        }

        // Solver settings (checked on save: SolverConfig)
        $solverConf = is_array($schedConfig['solverConfig'] ?? null) ? $schedConfig['solverConfig'] : [];
        $cutoffs = [];
        foreach (is_array($solverConf['teamCutoffs'] ?? null) ? array_filter($solverConf['teamCutoffs'], 'is_array') : [] as $c) {
            $max = (int) ($c['maxTeamNumber'] ?? 0);
            $latest = SolverConfig::minutes((string) ($c['latestStartTime'] ?? ''));
            if ($max > 0 && $latest !== null) {
                $cutoffs[] = ['maxTeamNumber' => $max, 'latestStartMin' => $latest];
            }
        }

        // Pair settings (PairConfig; checked on save): main -> alternate, the paired questions and the allowed combinations
        $pairing = PairConfig::of($schedConfig);
        $pairs = [];
        foreach ($pairing['pairs'] as $p) {
            $main = TeamList::key($p['main']);
            $alt = TeamList::key($p['alternate']);
            if ($main === '' || $alt === '' || $main === $alt) continue;
            $pairs[] = [$main, $alt];
            foreach ([$main, $alt] as $team) {
                if (!isset($teams[$team])) {
                    $report['warnings'][] = 'Pair ' . $main . ' + ' . $alt . ': team ' . $team . ' has not registered, so the pair has no effect.';
                }
            }
        }
        $pairEvents = [];
        foreach ($pairing['fieldIds'] as $id) {
            if (isset($events[(string) $id])) {
                $pairEvents[] = (string) $id;
            } else {
                $report['warnings'][] = 'Paired question ' . $id . ' is not a schedule question of "' . $selfScheduleForm->title . '", so it has no effect.';
            }
        }

        // Team keys are strings in the solver (PHP turns numeric array keys into ints)
        $solverTeams = [];
        foreach ($teams as $key => $team) {
            $solverTeams[(string) $key] = ['teamNumber' => (string) $key] + $team;
        }
        $existingValues = $this->loadExistingValues($teams, $eventFieldIds);
        [$pins, $report['pins']] = $this->pinsFor((int) $selfScheduleForm->id, $teams, $events, $existingValues, $keepOwn, $report['warnings']);
        $solverInput = [
            'events' => $events,
            'teams' => $solverTeams,
            'blockedIntervalsByTeam' => $blockedByTeam,
            'cutoffs' => $cutoffs,
            'pairs' => $pairs,
            'pairEvents' => $pairEvents,
            'pairAllow' => $pairing['allow'],
            'closerElsewhere' => $pairing['closerElsewhere'],
            'pins' => $pins,
        ];
        $report['solverInput'] = $solverInput;

        // Students whose block events clash with each other (#87): the block schedule sets them, the solver cannot
        // fix them. Student names carry " #<entry id>" to keep them unique within a team; shown without it.
        $report['blockClashes'] = array_map(fn ($c) => ['student' => preg_replace('/ #\d+$/', '', $c['student'])] + $c,
            ScheduleSolver::blockClashes($solverInput));

        // Everything the proposal and the apply plan depend on: identical input, identical result
        $report['inputHash'] = hash('sha256', json_encode([ScheduleSolver::class, ScheduleSolver::VERSION, ScheduleSolver::DEFAULT_NODE_BUDGET, (int) $selfScheduleForm->id,
            $solverInput, $existingValues, $eventFieldIds], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $result = $this->solved($report['inputHash'], $solverInput, $solve);
        if ($result === null) {
            $report['stale'] = true;   // not solved for this input in this session (Apply refuses)
            $report['teams'] = $teams;
            $report['blockers'] = self::blockers($problems, []);
            return $report;
        }
        foreach (($result['pairingWarnings'] ?? []) as $w) {
            $report['warnings'][] = $w;
        }

        $existing = [];
        foreach ($existingValues as $key => $byEvent) {
            foreach ($byEvent as $evKey => $raw) {
                $value = $this->stripStateSuffix(trim((string) $raw));
                if ($value !== '') {
                    $existing[$key][$evKey] = $value;
                }
            }
        }

        $report['teams'] = $teams;
        $report['solverResult'] = $result;
        $report['existingValues'] = $existingValues;
        $report['existingAssignments'] = $existing;
        $report['solverConfig'] = $solverConf;
        $report['plan'] = self::planApply($teams, $events, $result, $existingValues);
        $report['blockers'] = self::blockers($problems, $result);

        return $report;
    }

    /**
     * The solver result for this input: from the admin's session when this input was solved before (Apply writes
     * the proposal that was reviewed, and reopening the page is instant), else solved now ($solve) or null.
     */
    private function solved(string $hash, array $solverInput, bool $solve): ?array
    {
        $session = Factory::getApplication()->getSession();
        $cache = (array) $session->get(self::SESSION_KEY, []);
        if (isset($cache[$hash])) {
            return $cache[$hash];
        }
        if (!$solve) {
            return null;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit((int) ScheduleSolver::DEFAULT_TIME_BUDGET + 30);
        }
        $result = (new ScheduleSolver())->solve($solverInput);
        if (empty($result['stats']['timedOut'])) {
            $cache[$hash] = $result;
            $session->set(self::SESSION_KEY, array_slice($cache, -self::SESSION_KEEP, null, true));
        }
        return $result;
    }

    /**
     * Why this proposal must not be applied: $problems found while reading the configuration, and a solve that ran
     * out of time (it then returns no placements, and Apply would clear every stored pick).
     *
     * @return string[]
     */
    public static function blockers(array $problems, array $result): array
    {
        if (!empty($result['stats']['timedOut'])) {
            $problems[] = 'The solver ran out of time, so this proposal is incomplete. Open the page again; if it keeps happening, the schedule is too large for the solver.';
        }

        return $problems;
    }

    /**
     * What Apply writes, per team and SCHEDULE field (ScheduleSolver::need()): the proposed slot ("<slot>:selected"),
     * "Will not participate" where no student of the team is registered for the event, '' where the solver could not
     * place the event (a stored pick would clash with the new ones) and where the team's show rule hides the
     * question (marked 'rule': recorded as a rule change). Unchanged values are not written.
     * The fingerprint identifies the plan, so Apply can refuse one the admin has not seen.
     */
    public static function planApply(array $teams, array $events, array $result, array $existingValues): array
    {
        $plan = self::emptyPlan();
        foreach ($teams as $key => $team) {
            $key = (string) $key;
            $writes = 0;
            foreach ($events as $evKey => $ev) {
                $need = ScheduleSolver::need($team, (string) $evKey, $ev);
                $proposal = $result['proposals'][$key][$evKey] ?? null;
                $target = match ($need) {
                    ScheduleSolver::NOT_SHOWN => '',
                    ScheduleSolver::NO_STUDENT => ScheduleValidator::NOT_PARTICIPATING,
                    default => $proposal !== null ? $proposal . ':selected' : '',
                };
                $old = (string) ($existingValues[$key][$evKey] ?? '');
                if ($old === $target) {
                    continue;
                }
                $plan['writes'][] = ['team' => $key, 'fieldId' => (int) $ev['fieldId'], 'value' => $target, 'old' => $old]
                    + ($need === ScheduleSolver::NOT_SHOWN ? ['rule' => true] : []);
                $writes++;
                if ($need === ScheduleSolver::NOT_SHOWN) {
                    $plan['notShown']++;
                } elseif ($need === ScheduleSolver::NO_STUDENT) {
                    $plan['notParticipating']++;
                } elseif ($proposal === null) {
                    $plan['cleared']++;
                } else {
                    $plan['slots']++;
                    if (trim($old) !== '') {
                        $plan['changed']++;
                    }
                    if (isset($team['assumed'][(string) $evKey])) {
                        $plan['assumed']++;
                    }
                }
            }
            if ($writes && empty($team['selfScheduleSubmissionId'])) {
                $plan['newEntries']++;
            }
        }
        $plan['fingerprint'] = hash('sha256', json_encode($plan['writes'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $plan;
    }

    /**
     * Write the proposal the admin reviewed ($fingerprint) into the teams' self-schedule entries, creating
     * entries that do not exist yet. Runs under the tournament's lock (public submissions check capacity under
     * the same lock), re-solves, and refuses when the result differs from what was reviewed. Sends no emails.
     * Clears the form's pins (U11 decision 22) and records the entries it wrote (the Reminders page reads it).
     *
     * @throws ValidationException with a message for the admin
     */
    public function applyProposal(int $tournamentId, int $formId, string $fingerprint, bool $keepOwn = false): array
    {
        $db = $this->getDatabase();

        return TournamentMutex::run($db, $tournamentId, function () use ($db, $tournamentId, $formId, $fingerprint, $keepOwn) {
            // Inputs read again under the lock; the result comes from the session, never solved here (the lock
            // would be held for the whole search while public submissions wait)
            $report = $this->buildReport($tournamentId, $formId, false, $keepOwn);
            if ($report['tournament']->status === TournamentStatus::HIDDEN) {
                throw new ValidationException(TournamentLock::MESSAGE);   // hidden since the controller checked
            }
            if ($report['blockers']) {
                throw new ValidationException(implode(' ', $report['blockers']));
            }
            if (!empty($report['stale'])) {
                throw new ValidationException(self::CHANGED);
            }
            $form = $report['selfScheduleFormDef'];
            if (!$form || !$report['events'] || !$report['teams']) {
                throw new ValidationException(trim('There is no proposal to apply. ' . implode(' ', $report['warnings'])));
            }
            $plan = $report['plan'];
            if (!hash_equals($plan['fingerprint'], $fingerprint)) {
                throw new ValidationException(self::CHANGED);
            }

            $now = Factory::getDate()->toSql();
            $entryOf = [];
            $valuesOf = [];
            $ruleValuesOf = [];   // picks a show rule hides: removed as the public form would, recorded as "rule" (#6)
            $db->transactionStart();
            try {
                foreach ($plan['writes'] as $w) {
                    $team = $report['teams'][$w['team']];
                    if (!isset($entryOf[$w['team']])) {
                        $entryOf[$w['team']] = $team['selfScheduleSubmissionId']
                            ?: $this->createSelfScheduleSubmission($team['rootSubmissionId'], (int) $form->id, $tournamentId, $team['isTest'], $now);
                    }
                    if (!empty($w['rule'])) {
                        $ruleValuesOf[$w['team']][(int) $w['fieldId']] = (string) $w['value'];
                    } else {
                        $valuesOf[$w['team']][(int) $w['fieldId']] = (string) $w['value'];
                    }
                }
                // Existing entries: changed picks are recorded as the admin's "solver" changes (#81); new entries are first answers
                $writer = new ValueWriter($db);
                foreach ($valuesOf as $key => $values) {
                    if ($report['teams'][$key]['selfScheduleSubmissionId']) {
                        $writer->change($entryOf[$key], $values, ValueWriter::SOLVER);
                    } else {
                        $writer->insertNew($entryOf[$key], $values);
                    }
                }
                foreach ($ruleValuesOf as $key => $values) {
                    $writer->clear($entryOf[$key], array_keys($values), ValueWriter::RULE);   // only stored picks are written
                }
                // Entries that existed and changed are marked edited, as an edit by the team would be
                foreach ($entryOf as $key => $submissionId) {
                    if ($report['teams'][$key]['selfScheduleSubmissionId']) {
                        $db->setQuery($db->getQuery(true)
                            ->update($db->quoteName('#__regforms_submissions'))
                            ->set($db->quoteName('status') . ' = ' . $db->quote('edited'))
                            ->set($db->quoteName('modified') . ' = ' . $db->quote($now))
                            ->where($db->quoteName('id') . ' = ' . (int) $submissionId))->execute();
                    }
                }
                $pins = new SolverPins($db);
                $pinsCleared = $pins->clear((int) $form->id);
                $pins->recordApply((int) $form->id, array_values($entryOf), (int) Factory::getApplication()->getIdentity()->id ?: null);
                $db->transactionCommit();
                Factory::getApplication()->getSession()->clear(self::SESSION_KEY);   // the entries changed; nothing cached applies
            } catch (\Throwable $e) {
                $db->transactionRollback();
                throw $e;
            }

            return [
                'teams' => count($entryOf),
                'slots' => $plan['slots'],
                'changed' => $plan['changed'],
                'cleared' => $plan['cleared'],
                'notParticipating' => $plan['notParticipating'],
                'notShown' => $plan['notShown'],
                'newEntries' => $plan['newEntries'],
                'pinsCleared' => $pinsCleared,
            ];
        });
    }

    // ──────────────────────────────────────────────────────────────
    // Pins (plan Phase 7, U11)
    // ──────────────────────────────────────────────────────────────

    /**
     * The pins the solver keeps (team => event key => start), and what the page shows of each: the admin's stored pins
     * and, with $keepOwn, each team's own stored pick (the admin's pin wins on the same cell). A stored pin the solver
     * cannot keep (its team is left out, no student has the event any more or the team's answers hide it, the time is
     * not a timeslot any more) is left out with a warning; it stays stored until Apply or Clear pins.
     *
     * @return array{0: array, 1: array}
     */
    private function pinsFor(int $formId, array $teams, array $events, array $existingValues, bool $keepOwn, array &$warnings): array
    {
        $pins = [];
        $meta = [];
        $isSlot = fn (string $evKey, string $start): bool => in_array($start, array_column($events[$evKey]['timeslots'], 'startTime'), true);
        $needs = fn (string $key, string $evKey): bool => ScheduleSolver::need($teams[$key], $evKey, $events[$evKey]) === ScheduleSolver::NEEDED;
        if ($keepOwn) {
            foreach ($existingValues as $key => $byEvent) {
                foreach ($byEvent as $evKey => $raw) {
                    [$key, $evKey] = [(string) $key, (string) $evKey];
                    $start = $this->stripStateSuffix(trim((string) $raw));
                    if ($start !== '' && isset($events[$evKey]) && $isSlot($evKey, $start) && $needs($key, $evKey)) {
                        $pins[$key][$evKey] = $start;
                        $meta[$key][$evKey] = ['start' => $start, 'source' => 'own', 'userId' => null, 'created' => ''];
                    }
                }
            }
        }
        $teamOf = [];
        foreach ($teams as $key => $team) {
            $teamOf[(int) $team['rootSubmissionId']] = (string) $key;
        }
        $eventOf = [];
        foreach ($events as $evKey => $ev) {
            $eventOf[(int) $ev['fieldId']] = (string) $evKey;
        }
        $leftOut = 0;
        foreach ((new SolverPins($this->getDatabase()))->forForm($formId) as $entryId => $byField) {
            foreach ($byField as $fieldId => $pin) {
                $key = $teamOf[$entryId] ?? null;
                $evKey = $eventOf[$fieldId] ?? null;
                if ($key === null || $evKey === null) {
                    $leftOut++;
                    continue;
                }
                $what = 'The pin of team ' . $teams[$key]['teamNumber'] . ', "' . $events[$evKey]['label'] . '" at ' . $pin['start'] . ', is left out: ';
                if (!$needs($key, $evKey)) {
                    $warnings[] = $what . 'no student of the team has the event any more, or the team\'s answers hide the question.';
                } elseif (!$isSlot($evKey, $pin['start'])) {
                    $warnings[] = $what . 'that time is no longer a timeslot of the event.';
                } else {
                    $pins[$key][$evKey] = $pin['start'];
                    $meta[$key][$evKey] = ['source' => 'admin'] + $pin;
                }
            }
        }
        if ($leftOut) {
            $warnings[] = $leftOut . ($leftOut === 1 ? ' pin is' : ' pins are') . ' left out: the team is not scheduled (no team number, or its number entered twice), or the question has no event name.';
        }

        return [$pins, $meta];
    }

    /**
     * One cell of the proposal, for the pin dialog: the team, the event, its proposal and pin, and per timeslot the
     * places (after entries the solver does not schedule), how many other teams are pinned and proposed there, and
     * what pinning this cell there would break against the other pins and the block events (decision 21: warned,
     * not refused) or accept as an allowed conflict.
     *
     * @throws ValidationException
     */
    public function cellOptions(int $tournamentId, int $formId, int $teamEntryId, int $fieldId, bool $keepOwn): array
    {
        $report = $this->buildReport($tournamentId, $formId, true, $keepOwn);
        [$key, $evKey] = $this->cellOf($report, $formId, $teamEntryId, $fieldId);
        $ev = $report['events'][$evKey];
        $result = $report['solverResult'];
        $pins = $result['pinned'] ?? [];
        $slots = [];
        foreach ($ev['timeslots'] as $ts) {
            $start = (string) $ts['startTime'];
            $trial = $pins;
            $trial[$key][$evKey] = $start;
            $check = ScheduleSolver::pinCheck($report['solverInput'], $trial, $key, $evKey);
            $pinned = $proposed = 0;
            foreach ($result['proposals'] as $team => $byEvent) {
                if ((string) $team !== $key && ($byEvent[$evKey] ?? null) === $start) {
                    isset($pins[$team][$evKey]) ? $pinned++ : $proposed++;
                }
            }
            $slots[] = ['start' => $start, 'places' => !empty($ts['full']) ? 0 : ((int) $ts['capacity'] > 0 ? (int) $ts['capacity'] : null),
                'pinned' => $pinned, 'proposed' => $proposed] + $check;
        }

        return [
            'team' => (string) $report['teams'][$key]['teamNumber'],
            'event' => (string) $ev['label'],
            'proposal' => $result['proposals'][$key][$evKey] ?? null,
            'pin' => $report['pins'][$key][$evKey] ?? null,
            'slots' => $slots,
        ];
    }

    /**
     * Pin a cell to a timeslot (replacing its pin). The time must be a timeslot of the question and the team must
     * need the event; any other rule it breaks is the admin's call (decision 21).
     *
     * @throws ValidationException
     */
    public function setPin(int $tournamentId, int $formId, int $teamEntryId, int $fieldId, string $start): void
    {
        $report = $this->buildReport($tournamentId, $formId, false);
        [, $evKey] = $this->cellOf($report, $formId, $teamEntryId, $fieldId);
        $ev = $report['events'][$evKey];
        if (!in_array($start, array_column($ev['timeslots'], 'startTime'), true)) {
            throw new ValidationException('"' . $start . '" is not a timeslot of "' . $ev['label'] . '".');
        }
        (new SolverPins($this->getDatabase()))->set($formId, $teamEntryId, $fieldId, $start, (int) Factory::getApplication()->getIdentity()->id ?: null);
    }

    /** @throws ValidationException unless the form is a schedule form of the tournament */
    public function removePin(int $tournamentId, int $formId, int $teamEntryId, int $fieldId): void
    {
        $this->assertScheduleForm($tournamentId, $formId);
        (new SolverPins($this->getDatabase()))->remove($formId, $teamEntryId, $fieldId);
    }

    /** @return int pins removed @throws ValidationException unless the form is a schedule form of the tournament */
    public function clearPins(int $tournamentId, int $formId): int
    {
        $this->assertScheduleForm($tournamentId, $formId);

        return (new SolverPins($this->getDatabase()))->clear($formId);
    }

    private function assertScheduleForm(int $tournamentId, int $formId): void
    {
        if (!in_array($formId, array_map(fn ($f) => (int) $f->id, $this->findScheduleForms($tournamentId)), true)) {
            throw new ValidationException('That form is not a schedule form of this tournament.');
        }
    }

    /**
     * [team key, event key] of a cell the team needs, in the report of the form asked for.
     *
     * @throws ValidationException
     */
    private function cellOf(array $report, int $formId, int $teamEntryId, int $fieldId): array
    {
        if (!$report['selfScheduleFormDef'] || (int) $report['selfScheduleFormDef']->id !== $formId || !$report['events']) {
            throw new ValidationException(trim('There is no proposal for that form. ' . implode(' ', $report['warnings'])));
        }
        $key = null;
        foreach ($report['teams'] as $k => $team) {
            if ((int) $team['rootSubmissionId'] === $teamEntryId) {
                $key = (string) $k;
            }
        }
        $evKey = isset($report['events'][(string) $fieldId]) ? (string) $fieldId : null;
        if ($key === null || $evKey === null) {
            throw new ValidationException('That team or event is not in the proposal (the page may be out of date).');
        }
        if (ScheduleSolver::need($report['teams'][$key], $evKey, $report['events'][$evKey]) !== ScheduleSolver::NEEDED) {
            throw new ValidationException('Team ' . $report['teams'][$key]['teamNumber'] . ' does not need "' . $report['events'][$evKey]['label']
                . '": no student of the team has the event, or the team\'s answers hide the question.');
        }

        return [$key, $evKey];
    }

    // ──────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────

    /**
     * Schedule questions a team's show rules decide (#6, decision 10), from its team entry's and self-schedule
     * entry's stored answers, planning for the worst case (ShowRules::plannedVisibility()):
     *   $team['notShown'][eventKey] = the rule that hides the question;
     *   $team['assumed'][eventKey]  = the unanswered question it depends on (assumed shown: the answer may still come;
     *                                 a team without a self-schedule entry has answered nothing on that form).
     * Part of the solver input, so an answer that changes either changes the input hash.
     */
    public function markNotShown(array &$teams, int $tournamentId, object $rootForm, object $selfScheduleForm, array $eventFieldIds): void
    {
        $validator = new SubmissionValidator($this->getDatabase());
        $rules = $validator->formRules($validator->getFormDefinition($tournamentId, (int) $selfScheduleForm->id));
        $eventOf = array_flip(array_map('intval', $eventFieldIds));
        $ruleOf = array_column(array_filter($rules, fn ($r) => $r[1] !== null), 1, 0);
        if (!array_intersect_key($eventOf, $ruleOf)) {
            return;   // no schedule question has a rule
        }
        $teamRules = $validator->formRules($validator->getFormDefinition($tournamentId, (int) $rootForm->id));
        $labels = [];
        foreach ([(int) $rootForm->id, (int) $selfScheduleForm->id] as $formId) {
            foreach ($validator->getFields($formId) as $id => $field) {
                $labels[(int) $id] = (string) $field->label;
            }
        }
        foreach ($teams as &$team) {
            $teamAnswers = $this->storedAnswers($team['rootSubmissionId']);
            $answers = ($team['selfScheduleSubmissionId'] ? $this->storedAnswers($team['selfScheduleSubmissionId']) : []) + $teamAnswers;
            $unknown = [];
            $above = ShowRules::plannedVisibility($teamRules, $teamAnswers, [], $unknown);
            foreach (ShowRules::plannedVisibility($rules, $answers, $above, $unknown) as $fieldId => $state) {
                if (!isset($eventOf[$fieldId])) {
                    continue;
                }
                $evKey = (string) $eventOf[$fieldId];
                if ($state === ShowRules::HIDDEN) {
                    $team['notShown'][$evKey] = ShowRules::describe($ruleOf[$fieldId], $labels[$ruleOf[$fieldId]['fieldId']] ?? '');
                } elseif ($state === ShowRules::ASSUMED) {
                    $team['assumed'][$evKey] = $labels[$unknown[$fieldId]] ?? '';
                }
            }
        }
        unset($team);
    }

    /** field id => stored answer of a submission */
    private function storedAnswers(int $submissionId): array
    {
        $db = $this->getDatabase();

        return $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['field_id', 'value']))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('submission_id') . ' = ' . $submissionId))->loadAssocList('field_id', 'value') ?: [];
    }

    /** Tournaments that have at least one form with a schedule configuration (the landing list). */
    public function getTournamentSummaries(): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('DISTINCT t.id, t.title, t.slug, t.status, t.created')
            ->from($db->quoteName('#__regforms_tournaments', 't'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'f') . ' ON f.tournament_id = t.id')
            ->where('f.schedule_config IS NOT NULL')
            ->where("f.schedule_config NOT IN ('', '{}', 'null')")
            ->order($db->quoteName('t.created') . ' DESC');
        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    public function loadTournament(int $id): ?object
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . (int) $id);
        return $db->setQuery($query)->loadObject() ?: null;
    }

    /** The tournament's forms with a schedule configuration, in form order. */
    public function findScheduleForms(int $tournamentId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->where($db->quoteName('schedule_config') . ' IS NOT NULL')
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]);
        $rows = $db->setQuery($query)->loadObjectList() ?: [];

        return array_values(array_filter($rows, fn ($r) => ScheduleValidator::scheduleConfigOf($r) !== []));
    }

    public function loadScheduleFields(int $formDefId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDefId)
            ->where($db->quoteName('field_type') . ' = ' . $db->quote('SCHEDULE'))
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]);
        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    public function findRootFormForLinked(object $linkedForm): ?object
    {
        $db = $this->getDatabase();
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

    /** Root entries in creation order; test entries only in a draft tournament. */
    public function loadRootSubmissions(int $tournamentId, int $rootFormDefId, bool $withTestEntries): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id, uuid, is_test, created')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $rootFormDefId)
            ->where($db->quoteName('parent_submission_id') . ' IS NULL')
            ->order([$db->quoteName('created'), $db->quoteName('id')]);
        if (!$withTestEntries) {
            $query->where($db->quoteName('is_test') . ' = 0');
        }
        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /** The form a field is on (id, title, parent_form_id, relationship_type), or null. */
    private function formOfField(int $fieldId): ?object
    {
        $db = $this->getDatabase();

        return $db->setQuery($db->getQuery(true)
            ->select('f.id, f.title, f.parent_form_id, f.relationship_type')
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'f') . ' ON f.id = ff.form_definition_id')
            ->where('ff.id = ' . $fieldId))->loadObject() ?: null;
    }

    private function fieldExists(int $fieldId): bool
    {
        $db = $this->getDatabase();

        return (bool) $db->setQuery($db->getQuery(true)->select('1')->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('id') . ' = ' . $fieldId))->loadResult();
    }

    /**
     * Stored picks of SCHEDULE fields per slot (a question and those it shares its timeslots with), except those of the
     * entries in $exceptSubmissionIds.
     */
    private function heldCounts(array $fieldIds, array $exceptSubmissionIds): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('value'))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->whereIn($db->quoteName('field_id'), array_map('intval', $fieldIds))
            ->where($db->quoteName('value') . ' != ' . $db->quote(''));
        if ($exceptSubmissionIds) {
            $query->where($db->quoteName('submission_id') . ' NOT IN (' . implode(',', array_map('intval', $exceptSubmissionIds)) . ')');
        }

        return ScheduleValidator::tallySlotValues($db->setQuery($query)->loadColumn() ?: []);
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
            ->where($db->quoteName('fd.relationship_type') . ' = ' . $db->quote('sub_form'))
            ->order($db->quoteName('s.id'));
        $ids = $db->setQuery($query)->loadColumn() ?: [];

        $students = [];
        foreach ($ids as $sid) {
            $sid = (int) $sid;
            $name = $nameFieldId ? $this->loadValue($sid, $nameFieldId) : '';
            $eventsStr = $eventsFieldId ? $this->loadValue($sid, $eventsFieldId) : '';
            $evList = $eventsStr ? array_values(array_filter(array_map('trim', explode('|', $eventsStr)))) : [];
            $students[] = [
                'submissionId' => $sid,
                // Unique per team: the solver tracks each student's time by name, and two students may share one
                'name' => ($name !== '' ? $name : 'Student') . ' #' . $sid,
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
            ->order([$db->quoteName('created') . ' DESC', $db->quoteName('id') . ' DESC']);
        $id = $db->setQuery($query, 0, 1)->loadResult();
        return $id ? (int) $id : null;
    }

    /** Stored values as saved (team key => event key => value); a team without a self-schedule entry has none. */
    private function loadExistingValues(array $teams, array $eventFieldIds): array
    {
        $existing = [];
        foreach ($teams as $key => $team) {
            if (!$team['selfScheduleSubmissionId']) continue;
            foreach ($eventFieldIds as $evKey => $fieldId) {
                $existing[(string) $key][$evKey] = $this->loadValue((int) $team['selfScheduleSubmissionId'], (int) $fieldId);
            }
        }
        return $existing;
    }

    /** A new self-schedule entry under a team; a test entry when the team's entry is one. */
    private function createSelfScheduleSubmission(int $rootSubmissionId, int $formId, int $tournamentId, int $isTest, string $now): int
    {
        $db = $this->getDatabase();
        $sub = (object) [
            'uuid' => $this->generateUuid(),
            'tournament_id' => $tournamentId,
            'form_definition_id' => $formId,
            'parent_submission_id' => $rootSubmissionId,
            'status' => 'submitted',
            'submitted_by_email' => null,
            'is_test' => $isTest ? 1 : 0,
            'created' => $now,
            'modified' => $now,
        ];
        $db->insertObject('#__regforms_submissions', $sub);
        return (int) $db->insertid();
    }

    /**
     * Strip a trailing ":state" suffix from a stored schedule value so it can be compared with a proposal
     * ("Mon 09:00" or "09:00"); as ScheduleValidator::tallySlotValues(), only a non-numeric tail is a state.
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

    private static function emptyPlan(): array
    {
        return ['writes' => [], 'slots' => 0, 'changed' => 0, 'cleared' => 0, 'notParticipating' => 0, 'notShown' => 0, 'assumed' => 0, 'newEntries' => 0, 'fingerprint' => ''];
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
