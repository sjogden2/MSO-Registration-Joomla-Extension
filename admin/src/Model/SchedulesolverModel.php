<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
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
 * Teams are the division entries, identified by the Team Number Field (TeamList::key: "012" = "12"); test entries
 * count only while the tournament is a draft. The proposal covers one self-schedule form (single-select).
 * The public readers (schedule forms, division, team entries, show rules) are also the Schedule report's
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
     * Everything the view needs: tournament, the schedule forms and the one shown, events, teams, the solver result,
     * warnings, stored values, pins and the apply plan. $keepOwn (U11 decision 20, off by default): each team's own
     * stored pick is kept, as a pin.
     *
     * Shared timeslots (plan Phase 13c): the form is solved together with the forms its questions share timeslots
     * with (SharedSlots::run()), in one search where the shared questions share their places; the report shows this
     * form's part (its teams and events) and the plan covers the whole run (Apply writes every form of it).
     *
     * $solve: solve when this input has no result in the session yet. $stored (Q4, Phase 10): the page as opened,
     * before Solve: the stored picks only, no result even when the session holds one ('stale' is then set).
     */
    public function buildReport(int $tournamentId, int $formId = 0, bool $solve = true, bool $keepOwn = false, bool $stored = false): array
    {
        $db = $this->getDatabase();

        $tournament = $this->loadTournament($tournamentId);
        if (!$tournament) {
            throw new ValidationException(Text::_('COM_REGFORMS_GONE_TOURNAMENT'));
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
            // Phase 13c: the forms solved with this one (id => title; just this one when it shares nothing), the
            // other forms' questions each event shares its timeslots with ("Form — Question"), the solver's team key
            // of this form's teams (prefix), every form's part and plan, and the whole run's result
            'run' => [],
            'sharedWith' => [],
            'keyPrefix' => '',
            'parts' => [],
            'plans' => [],
            'runResult' => null,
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

        // The forms solved together: this one and those it shares timeslots with (a form that cannot be read is left
        // out of the run, with a warning; its entries' picks then count as places taken)
        $selfId = (int) $selfScheduleForm->id;
        $snapshot = SharedSlots::snapshot($db, $tournamentId);
        $formsById = [];
        foreach ($scheduleForms as $form) {
            $formsById[(int) $form->id] = $form;
        }
        $parts = [];
        foreach (SharedSlots::run($selfId, $snapshot['fields'], $snapshot['forms']) as $id) {
            if (isset($formsById[$id])) {
                $parts[$id] = $this->formPart($tournament, $formsById[$id]);
            }
        }
        $own = $parts[$selfId];
        $report['events'] = $own['events'];
        $report['eventFieldIds'] = $own['eventFieldIds'];
        $report['lastApply'] = (new SolverPins($db))->lastApply($selfId);
        foreach ($own['sharedGroups'] as $evKey => $group) {
            foreach ($group as $id) {
                if ($id !== (int) $evKey) {
                    $report['sharedWith'][$evKey][] = SharedSlots::name($id, $snapshot['fields'], $snapshot['forms']);
                }
            }
        }
        if (!$own['ready']) {
            $report['warnings'] = $own['warnings'];
            return $report;
        }
        $runWarnings = [];
        foreach ($parts as $id => $part) {
            if (!$part['ready']) {
                $runWarnings[] = '"' . $part['form']->title . '" shares timeslots with this form but cannot be solved with it, so its entries\' picks count as places taken: '
                    . implode(' ', $part['warnings']);
                unset($parts[$id]);
            }
        }

        // Places held by entries the run does not schedule (every form's teams are scheduled by it)
        $scheduled = [];
        foreach ($parts as $part) {
            array_push($scheduled, ...array_values(array_filter(array_column($part['teams'], 'selfScheduleSubmissionId'))));
        }
        foreach ($parts as $id => &$part) {
            $this->holdPlaces($part, $scheduled);
            $existingValues = $this->loadExistingValues($part['teams'], $part['eventFieldIds']);
            $part['existingValues'] = $existingValues;
            [$part['pins'], $part['pinMeta']] = $this->pinsFor($id, $part['teams'], $part['events'], $existingValues, $keepOwn, $part['warnings']);
        }
        unset($part);
        $own = $parts[$selfId];
        $report['events'] = $own['events'];
        $report['warnings'] = array_merge($own['warnings'], $runWarnings);
        $report['pins'] = $own['pinMeta'];

        $joint = count($parts) > 1;
        $prefixOf = fn (int $id): string => $joint ? $id . ':' : '';
        $report['keyPrefix'] = $prefixOf($selfId);
        foreach ($parts as $id => $part) {
            $report['run'][$id] = (string) $part['form']->title;
        }
        $solverInput = $joint ? self::jointInput($parts) : self::singleInput($own);
        $report['solverInput'] = $solverInput;

        // Students whose block events clash with each other (#87): the block schedule sets them, the solver cannot
        // fix them. Student names carry " #<entry id>" to keep them unique within a team; shown without it.
        $report['blockClashes'] = array_map(fn ($c) => ['student' => preg_replace('/ #\d+$/', '', $c['student'])] + $c,
            ScheduleSolver::blockClashes(self::singleInput($own)));

        // Why the proposal must not be applied: every form's, since Apply writes the whole run
        $problems = $own['problems'];
        foreach ($parts as $id => $part) {
            if ($id !== $selfId) {
                foreach ($part['problems'] as $p) {
                    $problems[] = '"' . $part['form']->title . '": ' . $p;
                }
            }
        }

        // Everything the proposal and the apply plan depend on: identical input, identical result
        $report['inputHash'] = hash('sha256', json_encode([ScheduleSolver::class, ScheduleSolver::VERSION, ScheduleSolver::DEFAULT_NODE_BUDGET, array_keys($parts),
            $solverInput, array_column($parts, 'existingValues'), array_column($parts, 'eventFieldIds')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        // The teams' stored picks (shown before Solve, and as "was" beside a proposal that differs)
        $existing = [];
        foreach ($own['existingValues'] as $key => $byEvent) {
            foreach ($byEvent as $evKey => $raw) {
                $value = $this->stripStateSuffix(trim((string) $raw));
                if ($value !== '') {
                    $existing[$key][$evKey] = $value;
                }
            }
        }
        $report['existingValues'] = $own['existingValues'];
        $report['existingAssignments'] = $existing;

        $result = $stored ? null : $this->solved($report['inputHash'], $solverInput, $solve);
        if ($result === null) {
            $report['stale'] = true;   // not solved for this input in this session (Apply refuses)
            $report['teams'] = $own['teams'];
            $report['blockers'] = self::blockers($problems, []);
            return $report;
        }
        $report['runResult'] = $result;

        // Each form's part of the result, and its plan; the plan Apply checks is the whole run's
        $plan = self::emptyPlan();
        foreach ($parts as $id => $part) {
            $partResult = $joint ? self::resultFor($result, $prefixOf($id), $part['teams'], $part['events']) : $result;
            $parts[$id]['result'] = $partResult;
            $report['plans'][$id] = self::planApply($part['teams'], $part['events'], $partResult, $part['existingValues']);
            foreach ($report['plans'][$id] as $k => $v) {
                if ($k === 'writes') {
                    foreach ($v as $w) {
                        $plan['writes'][] = ['form' => $id] + $w;
                    }
                } elseif ($k !== 'fingerprint') {
                    $plan[$k] += $v;
                }
            }
        }
        $plan['fingerprint'] = hash('sha256', json_encode($plan['writes'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $report['parts'] = $parts;
        foreach (($result['pairingWarnings'] ?? []) as $w) {
            $report['warnings'][] = $w;
        }

        $report['teams'] = $own['teams'];
        $report['solverResult'] = $parts[$selfId]['result'];
        $report['solverConfig'] = $own['solverConf'];
        $report['plan'] = $plan;
        $report['blockers'] = self::blockers($problems, $result);

        return $report;
    }

    /**
     * One form's part of a run: its events, teams and settings, read as the solver needs them (no places held yet,
     * no pins). 'ready' is false when the form cannot be solved (its warnings say why); 'problems' block Apply.
     */
    private function formPart(object $tournament, object $selfScheduleForm): array
    {
        $db = $this->getDatabase();
        $tournamentId = (int) $tournament->id;
        $part = ['form' => $selfScheduleForm, 'ready' => false, 'warnings' => [], 'problems' => [], 'events' => [], 'eventFieldIds' => [],
            'sharedGroups' => [], 'teams' => [], 'blockedByTeam' => [], 'cutoffs' => [], 'pairs' => [], 'pairEvents' => [], 'pairing' => PairConfig::of([]),
            'solverConf' => [], 'existingValues' => [], 'pins' => [], 'pinMeta' => []];

        $schedConfig = ScheduleValidator::scheduleConfigOf($selfScheduleForm);
        $validator = new ScheduleValidator($db);
        $eventsField = ScheduleEvents::eventsField($db, $schedConfig);
        $choices = $eventsField ? array_map('trim', $eventsField['options']) : null;

        // Events are keyed by field id, so SCHEDULE fields sharing a full name (multi-phase events) stay
        // separate; the full name is what students' answers are matched on.
        $events = [];
        foreach ($this->loadScheduleFields((int) $selfScheduleForm->id) as $sf) {
            $config = $sf->field_config ? json_decode($sf->field_config, true) : [];
            $fullName = trim((string) ($config['fullName'] ?? ''));
            if ($fullName === '') {
                $part['warnings'][] = 'Schedule field "' . $sf->label . '" has no event name, so it is left out.';
                continue;
            }
            if ($error = ScheduleEvents::passingTimeError($config['passingTime'] ?? 0, 'Schedule field "' . $sf->label . '"')) {
                $part['problems'][] = $error;
            }
            if ($choices !== null && !in_array($fullName, $choices, true)) {
                $part['problems'][] = 'Schedule field "' . $sf->label . '": its event "' . $fullName . '" is not a choice of the Student Events Field, so no student is matched to it.';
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
                $part['warnings'][] = $sf->label . ' lists ' . $startTime . ' more than once; it is one timeslot (capacity ' . $slots[$startTime]['capacity'] . ', as the site reads it).';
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
                // Phase 13c step 3: Cluster = as few timeslots as possible, without gaps (a preference; spread = as before)
                'timePreference' => ($config['timePreference'] ?? '') === 'cluster' ? 'cluster' : 'spread',
            ];
            $part['eventFieldIds'][$eventKey] = (int) $sf->id;
            $part['sharedGroups'][$eventKey] = SharedSlots::group((int) $sf->id, $config);
        }
        $part['events'] = $events;

        $divisionForm = $this->findDivisionForLinked($selfScheduleForm);
        if (!$divisionForm) {
            $part['warnings'][] = 'Could not find the division above "' . $selfScheduleForm->title . '".';
            return $part;
        }

        $fieldRefs = $schedConfig['fieldRefs'] ?? [];
        $teamNumberFieldId = (int) ($fieldRefs['teamNumberFieldId'] ?? 0);
        $studentNameFieldId = (int) ($fieldRefs['studentNameFieldId'] ?? 0);
        $studentEventsFieldId = (int) ($fieldRefs['studentEventsFieldId'] ?? 0);
        if (!$teamNumberFieldId || !$studentEventsFieldId || !$eventsField || !$this->fieldExists($teamNumberFieldId)) {
            // Without them no team or student is matched, and Apply would mark every event "Will not participate"
            $part['problems'][] = 'Set the Team Number and Student Events fields in the schedule configuration of "' . $selfScheduleForm->title . '" (one is not set, or its field was deleted).';
        }
        if (!$studentNameFieldId) {
            $part['warnings'][] = 'Set the Student Name field in the schedule configuration of "' . $selfScheduleForm->title . '"; students are shown by number until then.';
        }
        // Teams and their students are read from the team entry and its sub-form entries (loadTeamStudents)
        $formOf = fn (int $fieldId) => $fieldId ? $this->formOfField($fieldId) : null;
        if ($teamNumberFieldId && (!($f = $formOf($teamNumberFieldId)) || (int) $f->id !== (int) $divisionForm->id)) {
            $part['problems'][] = 'The Team Number field must be a field of the team form "' . $divisionForm->title . '".';
        }
        if ($studentEventsFieldId && (!($f = $formOf($studentEventsFieldId)) || $f->relationship_type !== 'sub_form' || (int) $f->parent_form_id !== (int) $divisionForm->id)) {
            $part['problems'][] = 'The Student Events field must be a field of a sub-form of the team form "' . $divisionForm->title . '" (the student entries).';
        }
        if ((int) $selfScheduleForm->parent_form_id !== (int) $divisionForm->id) {
            $part['problems'][] = 'The solver schedules forms linked directly to the team form; "' . $selfScheduleForm->title . '" is linked to another form.';
        }

        // Teams
        $teams = [];
        $duplicates = [];
        $withoutNumber = 0;
        $keys = new TeamKeys($db);
        $draft = $tournament->status === 'draft';
        foreach ($this->loadDivisionEntries($tournamentId, (int) $divisionForm->id, $draft) as $teamSub) {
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
                'divisionSubmissionId' => (int) $teamSub->id,
                'isTest' => (int) $teamSub->is_test,
                'selfScheduleSubmissionId' => $this->findSelfScheduleSubmissionId((int) $teamSub->id, (int) $selfScheduleForm->id),
                'students' => $this->loadTeamStudents((int) $teamSub->id, $studentNameFieldId, $studentEventsFieldId),
            ];
        }
        $this->markNotShown($teams, $tournamentId, $divisionForm, $selfScheduleForm, $part['eventFieldIds']);
        if ($withoutNumber) {
            $part['warnings'][] = $withoutNumber . ($withoutNumber === 1 ? ' team entry has' : ' team entries have') . ' no team number and ' . ($withoutNumber === 1 ? 'is' : 'are') . ' left out.';
        }
        if ($duplicates) {
            $part['warnings'][] = 'Team numbers entered more than once (only the first entry is scheduled): ' . implode(', ', array_keys($duplicates)) . '.';
        }
        $part['teams'] = $teams;

        // Block events: the teams of each timeslot (ranges expanded)
        foreach (ScheduleEvents::blockEventPassingErrors(is_array($schedConfig['blockEvents'] ?? null) ? $schedConfig['blockEvents'] : []) as $error) {
            $part['problems'][] = $error;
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
        $part['blockedByTeam'] = $blockedByTeam;

        // Solver settings (checked on save: SolverConfig)
        $solverConf = is_array($schedConfig['solverConfig'] ?? null) ? $schedConfig['solverConfig'] : [];
        foreach (is_array($solverConf['teamCutoffs'] ?? null) ? array_filter($solverConf['teamCutoffs'], 'is_array') : [] as $c) {
            $max = (int) ($c['maxTeamNumber'] ?? 0);
            $latest = SolverConfig::minutes((string) ($c['latestStartTime'] ?? ''));
            if ($max > 0 && $latest !== null) {
                $part['cutoffs'][] = ['maxTeamNumber' => $max, 'latestStartMin' => $latest];
            }
        }
        $part['solverConf'] = $solverConf;

        // Pair settings (PairConfig; checked on save): main -> alternate, the paired questions and the allowed combinations
        $pairing = PairConfig::of($schedConfig);
        foreach ($pairing['pairs'] as $p) {
            $main = TeamList::key($p['main']);
            $alt = TeamList::key($p['alternate']);
            if ($main === '' || $alt === '' || $main === $alt) continue;
            $part['pairs'][] = [$main, $alt];
            foreach ([$main, $alt] as $team) {
                if (!isset($teams[$team])) {
                    $part['warnings'][] = 'Pair ' . $main . ' + ' . $alt . ': team ' . $team . ' has not registered, so the pair has no effect.';
                }
            }
        }
        foreach ($pairing['fieldIds'] as $id) {
            if (isset($events[(string) $id])) {
                $part['pairEvents'][] = (string) $id;
            } else {
                $part['warnings'][] = 'Paired question ' . $id . ' is not a schedule question of "' . $selfScheduleForm->title . '", so it has no effect.';
            }
        }
        $part['pairing'] = $pairing;
        $part['ready'] = true;

        return $part;
    }

    /**
     * Places held by entries the run does not schedule (test entries in a live tournament, teams without a number or
     * entered twice, older self-schedule entries; with shared timeslots, a form that cannot be solved with the run):
     * the site counts every stored pick against capacity, so those places are taken. A slot with none left stays in
     * the input, marked full: the search skips it, a pin may still be there (U11).
     *
     * @param int[] $scheduled the self-schedule entries the run schedules (every form's)
     */
    private function holdPlaces(array &$part, array $scheduled): void
    {
        foreach ($part['events'] as $evKey => &$ev) {
            $group = $part['sharedGroups'][$evKey];
            $held = $this->heldCounts($group, $scheduled);
            foreach ($ev['timeslots'] as &$ts) {
                $taken = $held[$ts['startTime']] ?? 0;
                if ($ts['capacity'] > 0 && $taken > 0) {
                    $part['warnings'][] = $ev['label'] . ' at ' . $ts['startTime'] . ': ' . min($taken, $ts['capacity']) . ' of ' . $ts['capacity']
                        . ' places taken by entries the solver does not schedule (test entries, teams without a number or entered twice, a team\'s older self-schedule entries'
                        . (count($group) > 1 ? ', the entries of forms it shares its timeslots with that are not solved with it' : '') . ').';
                    $ts['taken'] = $taken;   // part of the supervisor's day for Cluster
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
    }

    /** The solver input of one form solved alone (team keys are the team numbers, as before Phase 13c). */
    private static function singleInput(array $part): array
    {
        $teams = [];
        foreach ($part['teams'] as $key => $team) {
            $teams[(string) $key] = ['teamNumber' => (string) $key] + $team;   // team keys are strings in the solver
        }

        return [
            'events' => $part['events'],
            'teams' => $teams,
            'blockedIntervalsByTeam' => $part['blockedByTeam'],
            'cutoffs' => $part['cutoffs'],
            'pairs' => $part['pairs'],
            'pairEvents' => $part['pairEvents'],
            'pairAllow' => $part['pairing']['allow'],
            'closerElsewhere' => $part['pairing']['closerElsewhere'],
            'pins' => $part['pins'],
        ];
    }

    /**
     * The solver input of several forms solved together (Phase 13c): team keys "<form id>:<team number>", each team,
     * event and cutoff scoped to its form, each form's pair settings, and the shared questions in one pool each.
     * Events keep their keys (field ids, unique in the tournament).
     */
    private static function jointInput(array $parts): array
    {
        $input = ['events' => [], 'teams' => [], 'blockedIntervalsByTeam' => [], 'cutoffs' => [], 'pairs' => [], 'pairEvents' => [], 'pools' => [], 'scopes' => [], 'pins' => []];
        foreach ($parts as $id => $part) {
            $scope = (string) $id;
            $key = fn (string $team): string => $id . ':' . $team;
            foreach ($part['events'] as $evKey => $ev) {
                $input['events'][(string) $evKey] = ['scope' => $scope] + $ev;
                $group = $part['sharedGroups'][$evKey];
                if (count($group) > 1) {
                    $input['pools'][(string) $evKey] = min($group);   // the group's smallest field id names it
                }
            }
            foreach ($part['teams'] as $team => $t) {
                $input['teams'][$key((string) $team)] = ['teamNumber' => (string) $team, 'number' => (string) $team, 'scope' => $scope] + $t;
                $input['blockedIntervalsByTeam'][$key((string) $team)] = $part['blockedByTeam'][(string) $team] ?? [];
            }
            foreach ($part['cutoffs'] as $c) {
                $input['cutoffs'][] = ['scope' => $scope] + $c;
            }
            foreach ($part['pairs'] as [$main, $alt]) {
                $input['pairs'][] = [$key($main), $key($alt)];
            }
            array_push($input['pairEvents'], ...$part['pairEvents']);
            $input['scopes'][$scope] = ['pairAllow' => $part['pairing']['allow'], 'closerElsewhere' => $part['pairing']['closerElsewhere']];
            foreach ($part['pins'] as $team => $byEvent) {
                $input['pins'][$key((string) $team)] = $byEvent;
            }
        }

        return $input;
    }

    /**
     * One form's part of a run's result, keyed by its own team numbers ($prefix taken off): its teams' proposals,
     * conflicts, allowed conflicts, pins and pin problems in its events, and its counts. The run's search figures
     * (optimal, nodes, time, timeout) stay the run's.
     */
    public static function resultFor(array $result, string $prefix, array $teams, array $events): array
    {
        $out = $result;
        foreach (['proposals', 'conflicts', 'acceptedConflicts', 'pinned', 'pinProblems', 'inConflict'] as $k) {
            $out[$k] = [];
            foreach (array_keys($teams) as $team) {
                $byEvent = array_intersect_key($result[$k][$prefix . $team] ?? [], $events);
                if ($byEvent || $k === 'proposals') {
                    $out[$k][(string) $team] = $byEvent;
                }
            }
        }
        $count = fn (array $byTeam): int => array_sum(array_map('count', $byTeam));
        $placed = $count(array_map(fn ($byEvent) => array_filter($byEvent, fn ($v) => $v !== null), $out['proposals']));
        $out['stats'] = ['teamsTotal' => count($teams), 'cellsAssigned' => $placed, 'cellsInfeasible' => $count($out['conflicts']),
            'pinned' => $count($out['pinned']), 'placedInConflict' => $count($out['inConflict'])] + $result['stats'];
        $out['status'] = $out['stats']['cellsInfeasible'] === 0 ? 'solved' : 'partial';

        return $out;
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
     * With shared timeslots (Phase 13c) the proposal is the whole run's: every form solved with this one is written.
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
            if (!$report['selfScheduleFormDef'] || !$report['events'] || !$report['teams']) {
                throw new ValidationException(trim('There is no proposal to apply. ' . implode(' ', $report['warnings'])));
            }
            $plan = $report['plan'];
            if (!hash_equals($plan['fingerprint'], $fingerprint)) {
                throw new ValidationException(self::CHANGED);
            }

            // Each write names its form (Phase 13c: a run writes every form solved together)
            $now = Factory::getDate()->toSql();
            $entryOf = [];        // form => team => self-schedule entry
            $valuesOf = [];
            $ruleValuesOf = [];   // picks a show rule hides: removed as the public form would, recorded as "rule" (#6)
            $db->transactionStart();
            try {
                foreach ($plan['writes'] as $w) {
                    [$form, $key] = [(int) $w['form'], $w['team']];
                    $team = $report['parts'][$form]['teams'][$key];
                    if (!isset($entryOf[$form][$key])) {
                        $entryOf[$form][$key] = $team['selfScheduleSubmissionId']
                            ?: $this->createSelfScheduleSubmission($team['divisionSubmissionId'], $form, $tournamentId, $team['isTest'], $now);
                    }
                    if (!empty($w['rule'])) {
                        $ruleValuesOf[$form][$key][(int) $w['fieldId']] = (string) $w['value'];
                    } else {
                        $valuesOf[$form][$key][(int) $w['fieldId']] = (string) $w['value'];
                    }
                }
                // Existing entries: changed picks are recorded as the admin's "solver" changes (#81); new entries are first answers
                $writer = new ValueWriter($db);
                foreach ($valuesOf as $form => $byTeam) {
                    foreach ($byTeam as $key => $values) {
                        if ($report['parts'][$form]['teams'][$key]['selfScheduleSubmissionId']) {
                            $writer->change($entryOf[$form][$key], $values, ValueWriter::SOLVER);
                        } else {
                            $writer->insertNew($entryOf[$form][$key], $values);
                        }
                    }
                }
                foreach ($ruleValuesOf as $form => $byTeam) {
                    foreach ($byTeam as $key => $values) {
                        $writer->clear($entryOf[$form][$key], array_keys($values), ValueWriter::RULE);   // only stored picks are written
                    }
                }
                // Entries that existed and changed are marked edited, as an edit by the team would be
                foreach ($entryOf as $form => $byTeam) {
                    foreach ($byTeam as $key => $submissionId) {
                        if ($report['parts'][$form]['teams'][$key]['selfScheduleSubmissionId']) {
                            $db->setQuery($db->getQuery(true)
                                ->update($db->quoteName('#__regforms_submissions'))
                                ->set($db->quoteName('status') . ' = ' . $db->quote('edited'))
                                ->set($db->quoteName('modified') . ' = ' . $db->quote($now))
                                ->where($db->quoteName('id') . ' = ' . (int) $submissionId))->execute();
                        }
                    }
                }
                // Every form of the run: its pins cleared; its Apply recorded when it wrote to it (the Reminders page
                // lists those entries, so a form this Apply left alone keeps its last one)
                $pins = new SolverPins($db);
                $pinsCleared = 0;
                $userId = (int) Factory::getApplication()->getIdentity()->id ?: null;
                foreach (array_keys($report['parts']) as $form) {
                    $pinsCleared += $pins->clear($form);
                    if (!empty($entryOf[$form])) {
                        $pins->recordApply($form, array_values($entryOf[$form]), $userId);
                    }
                }
                $db->transactionCommit();
                Factory::getApplication()->getSession()->clear(self::SESSION_KEY);   // the entries changed; nothing cached applies
            } catch (\Throwable $e) {
                $db->transactionRollback();
                throw $e;
            }

            return [
                'teams' => array_sum(array_map('count', $entryOf)),
                'slots' => $plan['slots'],
                'changed' => $plan['changed'],
                'cleared' => $plan['cleared'],
                'notParticipating' => $plan['notParticipating'],
                'notShown' => $plan['notShown'],
                'newEntries' => $plan['newEntries'],
                'pinsCleared' => $pinsCleared,
                'forms' => count($report['parts']),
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
            $teamOf[(int) $team['divisionSubmissionId']] = (string) $key;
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
        // The run's result, in the solver's keys (Phase 13c: "<form>:<team>" when forms are solved together)
        $run = $report['runResult'];
        $solverKey = $report['keyPrefix'] . $key;
        $runPins = $run['pinned'] ?? [];
        // The events whose places this one shares: itself, and the questions of the run it shares timeslots with
        $formOfEvent = [];
        foreach ($report['parts'] as $id => $part) {
            foreach (array_keys($part['events']) as $k) {
                $formOfEvent[(string) $k] = $id;
            }
        }
        $sharing = array_values(array_filter(array_map('strval', $report['parts'][$formId]['sharedGroups'][$evKey] ?? [$evKey]), fn ($k) => isset($formOfEvent[$k])));
        $slots = [];
        foreach ($ev['timeslots'] as $ts) {
            $start = (string) $ts['startTime'];
            $trial = $runPins;
            $trial[$solverKey][$evKey] = $start;
            $check = ScheduleSolver::pinCheck($report['solverInput'], $trial, $solverKey, $evKey);
            $pinned = $proposed = 0;
            $others = [];   // form title => teams of other forms there
            foreach ($run['proposals'] as $team => $byEvent) {
                foreach ($sharing as $k) {
                    if ((string) $team === $solverKey || ($byEvent[$k] ?? null) !== $start) continue;
                    isset($runPins[$team][$k]) ? $pinned++ : $proposed++;
                    if ($formOfEvent[$k] !== $formId) {
                        $title = $report['run'][$formOfEvent[$k]];
                        $others[$title] = ($others[$title] ?? 0) + 1;
                    }
                }
            }
            $slots[] = ['start' => $start, 'places' => !empty($ts['full']) ? 0 : ((int) $ts['capacity'] > 0 ? (int) $ts['capacity'] : null),
                'pinned' => $pinned, 'proposed' => $proposed,
                'others' => array_map(fn ($t, $n) => ['form' => $t, 'teams' => $n], array_keys($others), $others)] + $check;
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
            if ((int) $team['divisionSubmissionId'] === $teamEntryId) {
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
    public function markNotShown(array &$teams, int $tournamentId, object $divisionForm, object $selfScheduleForm, array $eventFieldIds): void
    {
        $validator = new SubmissionValidator($this->getDatabase());
        $rules = $validator->formRules($validator->getFormDefinition($tournamentId, (int) $selfScheduleForm->id));
        $eventOf = array_flip(array_map('intval', $eventFieldIds));
        $ruleOf = array_column(array_filter($rules, fn ($r) => $r[1] !== null), 1, 0);
        if (!array_intersect_key($eventOf, $ruleOf)) {
            return;   // no schedule question has a rule
        }
        $teamRules = $validator->formRules($validator->getFormDefinition($tournamentId, (int) $divisionForm->id));
        $labels = [];
        foreach ([(int) $divisionForm->id, (int) $selfScheduleForm->id] as $formId) {
            foreach ($validator->getFields($formId) as $id => $field) {
                $labels[(int) $id] = (string) $field->label;
            }
        }
        foreach ($teams as &$team) {
            $teamAnswers = $this->storedAnswers($team['divisionSubmissionId']);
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

    /**
     * Tournaments that have at least one form with a schedule configuration (the landing list), each with
     * ->forms: its schedule forms [title, solvable] (solvable: single-select, the kind the solver proposes for;
     * P38: a tournament with availability forms only is marked, not offered to the solver).
     */
    public function getTournamentSummaries(): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('t.id, t.title, t.slug, t.status, t.created, f.title AS form_title, f.schedule_config')
            ->from($db->quoteName('#__regforms_tournaments', 't'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'f') . ' ON f.tournament_id = t.id')
            ->where('f.schedule_config IS NOT NULL')
            ->where("f.schedule_config NOT IN ('', '{}', 'null')")
            ->order([$db->quoteName('t.created') . ' DESC', $db->quoteName('t.id') . ' DESC', $db->quoteName('f.sort_order'), $db->quoteName('f.id')]);
        $out = [];
        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
            $out[$row->id] ??= (object) ['id' => $row->id, 'title' => $row->title, 'slug' => $row->slug, 'status' => $row->status, 'created' => $row->created, 'forms' => []];
            $out[$row->id]->forms[] = ['title' => (string) $row->form_title,
                'solvable' => (ScheduleValidator::scheduleConfigOf($row)['variant'] ?? 'single_select') === 'single_select'];
        }

        return array_values($out);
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

    public function findDivisionForLinked(object $linkedForm): ?object
    {
        $db = $this->getDatabase();
        $current = $linkedForm;
        $safety = 10;
        while ($safety-- > 0) {
            if (!$current->parent_form_id) {
                return $current->relationship_type === 'division' ? $current : null;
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

    /** Division entries in creation order; test entries only in a draft tournament. */
    public function loadDivisionEntries(int $tournamentId, int $divisionFormId, bool $withTestEntries): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id, uuid, is_test, created')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $divisionFormId)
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

    private function findSelfScheduleSubmissionId(int $divisionSubmissionId, int $selfScheduleFormDefId): ?int
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('parent_submission_id') . ' = ' . (int) $divisionSubmissionId)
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
    private function createSelfScheduleSubmission(int $divisionSubmissionId, int $formId, int $tournamentId, int $isTest, string $now): int
    {
        $db = $this->getDatabase();
        $sub = (object) [
            'uuid' => $this->generateUuid(),
            'tournament_id' => $tournamentId,
            'form_definition_id' => $formId,
            'parent_submission_id' => $divisionSubmissionId,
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
