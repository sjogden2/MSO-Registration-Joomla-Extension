<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

/**
 * Constraint-satisfaction solver for self-schedule events.
 *
 * Given a structured input describing teams, events, student participation,
 * pre-assigned block events, capacity limits, team-number cutoffs, and
 * pairing constraints, produces a proposed assignment of
 * (team, event) -> timeslot.
 *
 * Pure PHP; no Joomla dependencies — the admin model is responsible for
 * building the input structure.
 */
class ScheduleSolver
{
    /** Maximum wall-clock time the solver is allowed to consume, in seconds. */
    public const DEFAULT_TIME_BUDGET = 10.0;

    /** @var float */
    private $timeBudget;

    /** @var float */
    private $deadline = 0.0;

    public function __construct(float $timeBudget = self::DEFAULT_TIME_BUDGET)
    {
        $this->timeBudget = $timeBudget;
    }

    /**
     * Solve and return a structured result.
     *
     * Expected input shape:
     *   events = [
     *     '<eventFullName>' => [
     *       'fullName' => string,
     *       'length' => int (minutes),
     *       'passingTime' => int (minutes),
     *       'timeslots' => [ [ 'startTime' => "Mon 09:00", 'startMin' => int,
     *                          'endMin' => int, 'capacity' => int ], ... ],
     *     ],
     *   ]
     *   teams = [
     *     '<teamNumber>' => [
     *       'teamNumber' => string,
     *       'submissionId' => int|null,
     *       'students' => [ [ 'name' => string, 'events' => [fullName,...] ], ... ],
     *     ],
     *   ]
     *   blockedIntervalsByTeam = [
     *     '<teamNumber>' => [ [ 'start' => int, 'end' => int,
     *                           'passingStart' => int, 'passingEnd' => int,
     *                           'eventFullName' => string ], ... ],
     *   ]
     *   cutoffs = [ [ 'maxTeamNumber' => int, 'latestStartMin' => int ], ... ]
     *   pairings = [ [teamA, teamB], ... ]       (team numbers as strings)
     *   pairingRequiredEvents = [ fullName, ... ]
     */
    public function solve(array $input): array
    {
        $start = microtime(true);
        $this->deadline = $start + $this->timeBudget;

        $events = $input['events'] ?? [];
        $teams = $input['teams'] ?? [];
        $blockedByTeam = $input['blockedIntervalsByTeam'] ?? [];
        $cutoffs = $input['cutoffs'] ?? [];
        $pairings = $input['pairings'] ?? [];
        $requiredPairEvents = $input['pairingRequiredEvents'] ?? [];

        // ── 1. Build variables: (teamNumber, eventFullName) where team has at least
        //       one student doing that event. Record which students contribute.
        $variables = [];
        foreach ($teams as $teamNumber => $team) {
            foreach ($events as $evName => $_) {
                $participatingStudents = [];
                foreach ($team['students'] as $st) {
                    if (in_array($evName, $st['events'], true)) {
                        $participatingStudents[] = $st['name'];
                    }
                }
                if (!empty($participatingStudents)) {
                    $variables[$this->varKey($teamNumber, $evName)] = [
                        'teamNumber' => (string) $teamNumber,
                        'eventFullName' => $evName,
                        'students' => $participatingStudents,
                    ];
                }
            }
        }

        // ── 2. Build initial domains: prune by cutoff + block-event conflicts.
        //       Also track per-team, per-student already-blocked intervals used
        //       for conflict detection during search.
        $domains = [];
        $conflicts = [];  // teamNumber => eventFullName => reason string
        $infeasibleVars = [];

        foreach ($variables as $vkey => $v) {
            $teamNumber = $v['teamNumber'];
            $evName = $v['eventFullName'];
            $ev = $events[$evName];
            $length = (int) $ev['length'];

            $cutoffMin = $this->cutoffForTeam($teamNumber, $cutoffs);
            $studentBlockedIntervals = $this->gatherStudentBlockedIntervals(
                $v['students'],
                $blockedByTeam[$teamNumber] ?? [],
                $evName
            );

            $dom = [];
            foreach ($ev['timeslots'] as $tsIdx => $ts) {
                $sStart = (int) $ts['startMin'];
                $sEnd = (int) $ts['endMin'];

                if ($cutoffMin !== null && $sStart > $cutoffMin) continue;

                $conflictHit = false;
                foreach ($studentBlockedIntervals as $bi) {
                    if ($sStart < $bi['end'] && $bi['start'] < $sEnd) {
                        $conflictHit = true;
                        break;
                    }
                }
                if ($conflictHit) continue;

                $dom[] = $tsIdx;
            }

            if (empty($dom)) {
                $reason = $this->explainNoDomain($ev, $cutoffMin, $studentBlockedIntervals);
                $conflicts[$teamNumber][$evName] = $reason;
                $infeasibleVars[$vkey] = true;
                continue;
            }

            $domains[$vkey] = $dom;
        }

        // ── 3. Pairing groups: collapse required-overlap events for each pair into
        //       a joint constraint. For assignment purposes we still use per-var
        //       decisions but enforce the pair constraint during search.
        [$pairConstraints, $pairingWarnings] = $this->buildPairConstraints(
            $pairings,
            $requiredPairEvents,
            $events,
            $variables
        );

        // Pre-populate sorted variable order by MRV + pair membership.
        $varOrder = $this->orderVariables($domains, $pairConstraints);

        // ── 4. Backtracking search.
        $assignment = [];  // vkey => timeslot index
        $capacityLeft = [];  // evName => tsIdx => remaining
        foreach ($events as $evName => $ev) {
            foreach ($ev['timeslots'] as $tsIdx => $ts) {
                $cap = (int) $ts['capacity'];
                $capacityLeft[$evName][$tsIdx] = $cap > 0 ? $cap : PHP_INT_MAX;
            }
        }

        $studentIntervals = [];  // teamNumber => studentName => list of [start,end] locked
        foreach ($blockedByTeam as $teamNumber => $blocks) {
            foreach ($blocks as $bi) {
                foreach ($this->studentsWithEvent($teams[$teamNumber]['students'] ?? [], $bi['eventFullName']) as $stName) {
                    $studentIntervals[$teamNumber][$stName][] = [
                        'start' => (int) $bi['start'],
                        'end' => (int) $bi['end'],
                    ];
                }
            }
        }

        $context = [
            'domains' => $domains,
            'variables' => $variables,
            'events' => $events,
            'teams' => $teams,
            'capacityLeft' => &$capacityLeft,
            'studentIntervals' => $studentIntervals,
            'pairConstraints' => $pairConstraints,
            'requiredPairEvents' => $requiredPairEvents,
            'pairings' => $pairings,
        ];

        $this->backtrack($varOrder, 0, $assignment, $context, $conflicts);

        // ── 5. Assemble output.
        $proposals = [];
        foreach ($teams as $teamNumber => $_) {
            foreach ($events as $evName => $_ev) {
                $proposals[(string) $teamNumber][$evName] = null;
            }
        }
        foreach ($assignment as $vkey => $tsIdx) {
            $v = $variables[$vkey];
            $proposals[$v['teamNumber']][$v['eventFullName']] =
                $events[$v['eventFullName']]['timeslots'][$tsIdx]['startTime'];
        }

        // Any variable that was neither assigned nor in initial conflicts is treated as infeasible.
        foreach ($variables as $vkey => $v) {
            if (isset($assignment[$vkey])) continue;
            if (isset($conflicts[$v['teamNumber']][$v['eventFullName']])) continue;
            $conflicts[$v['teamNumber']][$v['eventFullName']] =
                'Solver could not place this event (backtracking exhausted or timed out).';
        }

        $cellsAssigned = count($assignment);
        $cellsInfeasible = 0;
        foreach ($conflicts as $row) {
            $cellsInfeasible += count($row);
        }

        $status = $cellsInfeasible === 0 ? 'solved' : 'partial';

        return [
            'status' => $status,
            'proposals' => $proposals,
            'conflicts' => $conflicts,
            'pairingWarnings' => $pairingWarnings,
            'stats' => [
                'teamsTotal' => count($teams),
                'cellsAssigned' => $cellsAssigned,
                'cellsInfeasible' => $cellsInfeasible,
                'elapsedMs' => (int) round((microtime(true) - $start) * 1000),
                'timedOut' => microtime(true) >= $this->deadline,
            ],
        ];
    }

    // ──────────────────────────────────────────────────────────────────────

    private function backtrack(array $varOrder, int $idx, array &$assignment, array &$context, array &$conflicts): bool
    {
        if ($idx >= count($varOrder)) return true;
        if (microtime(true) >= $this->deadline) return false;

        $vkey = $varOrder[$idx];
        $v = $context['variables'][$vkey];
        $teamNumber = $v['teamNumber'];
        $evName = $v['eventFullName'];
        $students = $v['students'];

        // Skip variables whose domains were pre-emptied.
        if (!isset($context['domains'][$vkey])) {
            return $this->backtrack($varOrder, $idx + 1, $assignment, $context, $conflicts);
        }

        $candidates = $this->orderDomainValues(
            $context['domains'][$vkey],
            $context['events'][$evName],
            $students,
            $context['studentIntervals'][$teamNumber] ?? [],
            $context['teams'][$teamNumber]['students'] ?? [],
            $teamNumber,
            $evName,
            $context
        );

        foreach ($candidates as $tsIdx) {
            if ($context['capacityLeft'][$evName][$tsIdx] <= 0) continue;

            $ts = $context['events'][$evName]['timeslots'][$tsIdx];
            $sStart = (int) $ts['startMin'];
            $sEnd = (int) $ts['endMin'];

            // Student conflict check against locked intervals.
            if (!$this->studentsFree($students, $context['studentIntervals'][$teamNumber] ?? [], $sStart, $sEnd)) {
                continue;
            }

            // Pair constraint check: if this event is a required-pair event,
            // the partner team (if assigned already) must overlap.
            if (!$this->pairOk($vkey, $tsIdx, $assignment, $context)) {
                continue;
            }

            // Tentatively commit.
            $assignment[$vkey] = $tsIdx;
            $context['capacityLeft'][$evName][$tsIdx]--;
            $added = [];
            foreach ($students as $stName) {
                $context['studentIntervals'][$teamNumber][$stName][] = ['start' => $sStart, 'end' => $sEnd];
                $added[] = $stName;
            }

            if ($this->backtrack($varOrder, $idx + 1, $assignment, $context, $conflicts)) {
                return true;
            }

            // Rollback.
            unset($assignment[$vkey]);
            $context['capacityLeft'][$evName][$tsIdx]++;
            foreach ($added as $stName) {
                array_pop($context['studentIntervals'][$teamNumber][$stName]);
            }

            if (microtime(true) >= $this->deadline) return false;
        }

        // Could not place — record as a conflict so the caller sees it.
        $conflicts[$teamNumber][$evName] = 'No feasible timeslot once other teams were placed (capacity or student conflict).';

        // Continue with remaining variables so we produce as much of a solution as possible.
        $result = $this->backtrack($varOrder, $idx + 1, $assignment, $context, $conflicts);

        // If the continuation succeeds, keep the conflict entry; otherwise reset
        // the conflict we just recorded so a higher-level retry isn't poisoned.
        if (!$result) {
            unset($conflicts[$teamNumber][$evName]);
            if (empty($conflicts[$teamNumber])) unset($conflicts[$teamNumber]);
        }

        return $result;
    }

    /**
     * Order domain values by soft cost (passing-time overlap + non-required pair hints).
     * Lower cost first.
     */
    private function orderDomainValues(array $tsIndexes, array $ev, array $students, array $teamStudentIntervals, array $teamStudentsAll, string $teamNumber, string $evName, array $context): array
    {
        $passing = (int) $ev['passingTime'];
        $scored = [];
        foreach ($tsIndexes as $tsIdx) {
            $ts = $ev['timeslots'][$tsIdx];
            $sStart = (int) $ts['startMin'];
            $sEnd = (int) $ts['endMin'];
            $cost = 0;

            // Passing-time overlap penalty per student.
            $padStart = $sStart - $passing;
            $padEnd = $sEnd + $passing;
            foreach ($students as $stName) {
                foreach ($teamStudentIntervals[$stName] ?? [] as $iv) {
                    if ($padStart < $iv['end'] && $iv['start'] < $padEnd) {
                        $cost += 1;
                    }
                }
            }

            // Pair-sharing hint: non-required events.
            $cost += $this->pairSharingHintCost($teamNumber, $evName, $tsIdx, $ev, $context);

            $scored[] = [$cost, $tsIdx];
        }

        usort($scored, function ($a, $b) {
            return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
        });

        return array_map(fn ($r) => $r[1], $scored);
    }

    private function pairSharingHintCost(string $teamNumber, string $evName, int $tsIdx, array $ev, array $context): int
    {
        $cost = 0;
        $required = in_array($evName, $context['requiredPairEvents'], true);
        if ($required) return 0;  // hard constraint covers it

        foreach ($context['pairings'] as $pair) {
            if (!in_array($teamNumber, $pair, true)) continue;
            $partner = $pair[0] === $teamNumber ? $pair[1] : $pair[0];
            $partnerKey = $this->varKey($partner, $evName);
            if (!isset($context['variables'][$partnerKey])) continue;
            if (!isset($context['domains'][$partnerKey])) continue;

            // Is there at least one domain value for the partner that overlaps this slot?
            $mySlot = $ev['timeslots'][$tsIdx];
            $myStart = (int) $mySlot['startMin'];
            $myEnd = (int) $mySlot['endMin'];

            $anyOverlap = false;
            foreach ($context['domains'][$partnerKey] as $pIdx) {
                $pts = $ev['timeslots'][$pIdx];
                if ($myStart < (int) $pts['endMin'] && (int) $pts['startMin'] < $myEnd) {
                    $anyOverlap = true;
                    break;
                }
            }
            if (!$anyOverlap) $cost += 2;
        }
        return $cost;
    }

    private function pairOk(string $vkey, int $tsIdx, array $assignment, array $context): bool
    {
        foreach ($context['pairConstraints'] as $pc) {
            if ($pc['a'] !== $vkey && $pc['b'] !== $vkey) continue;
            $otherKey = $pc['a'] === $vkey ? $pc['b'] : $pc['a'];
            if (!isset($assignment[$otherKey])) continue;

            $v = $context['variables'][$vkey];
            $evName = $v['eventFullName'];
            $my = $context['events'][$evName]['timeslots'][$tsIdx];
            $their = $context['events'][$evName]['timeslots'][$assignment[$otherKey]];
            if (!((int) $my['startMin'] < (int) $their['endMin'] && (int) $their['startMin'] < (int) $my['endMin'])) {
                return false;
            }
        }
        return true;
    }

    private function studentsFree(array $studentNames, array $teamIntervals, int $sStart, int $sEnd): bool
    {
        foreach ($studentNames as $name) {
            foreach ($teamIntervals[$name] ?? [] as $iv) {
                if ($sStart < $iv['end'] && $iv['start'] < $sEnd) {
                    return false;
                }
            }
        }
        return true;
    }

    private function orderVariables(array $domains, array $pairConstraints): array
    {
        $keys = array_keys($domains);

        // Give paired variables a slight priority boost (smaller effective domain
        // means we should hit them early). Stable sort: domain size asc, then key.
        $pairSet = [];
        foreach ($pairConstraints as $pc) {
            $pairSet[$pc['a']] = true;
            $pairSet[$pc['b']] = true;
        }

        usort($keys, function ($a, $b) use ($domains, $pairSet) {
            $da = count($domains[$a]);
            $db = count($domains[$b]);
            if ($da !== $db) return $da <=> $db;
            $pa = isset($pairSet[$a]) ? 0 : 1;
            $pb = isset($pairSet[$b]) ? 0 : 1;
            if ($pa !== $pb) return $pa <=> $pb;
            return strcmp($a, $b);
        });

        return $keys;
    }

    private function buildPairConstraints(array $pairings, array $requiredEvents, array $events, array $variables): array
    {
        $constraints = [];
        $warnings = [];

        foreach ($pairings as $pair) {
            if (count($pair) !== 2) continue;
            [$a, $b] = [(string) $pair[0], (string) $pair[1]];

            foreach ($requiredEvents as $evName) {
                if (!isset($events[$evName])) {
                    $warnings[] = "Required pair event '$evName' not present on the schedule.";
                    continue;
                }
                $aKey = $this->varKey($a, $evName);
                $bKey = $this->varKey($b, $evName);
                $aHas = isset($variables[$aKey]);
                $bHas = isset($variables[$bKey]);
                if (!$aHas || !$bHas) {
                    // Only one side participates — nothing to enforce.
                    continue;
                }
                $constraints[] = ['a' => $aKey, 'b' => $bKey, 'event' => $evName];
            }
        }

        return [$constraints, $warnings];
    }

    private function cutoffForTeam(string $teamNumber, array $cutoffs): ?int
    {
        $tn = (int) $teamNumber;
        if ($tn <= 0) return null;
        $best = null;
        foreach ($cutoffs as $c) {
            $max = (int) ($c['maxTeamNumber'] ?? 0);
            $latest = (int) ($c['latestStartMin'] ?? 0);
            if ($max > 0 && $tn <= $max) {
                if ($best === null || $latest < $best) $best = $latest;
            }
        }
        return $best;
    }

    private function gatherStudentBlockedIntervals(array $studentNames, array $teamBlocked, string $evName): array
    {
        // For domain pruning, we want any block interval for any student on this team
        // that would conflict with a self-schedule slot for this event. Since block
        // intervals are already per-team + per-block-event, all apply to all students
        // who have that block event. We pre-built them per team; here we just return
        // them verbatim — the solver checks overlap against all of them.
        return array_values($teamBlocked);
    }

    private function studentsWithEvent(array $students, string $evName): array
    {
        $out = [];
        foreach ($students as $st) {
            if (in_array($evName, $st['events'], true)) $out[] = $st['name'];
        }
        return $out;
    }

    private function explainNoDomain(array $ev, ?int $cutoffMin, array $blockedIntervals): string
    {
        $reasons = [];
        if ($cutoffMin !== null) {
            $reasons[] = 'team-number cutoff removed all late slots';
        }
        if (!empty($blockedIntervals)) {
            $reasons[] = 'all slots conflict with a pre-assigned block event for a participating student';
        }
        if (empty($reasons)) {
            $reasons[] = 'no timeslots configured for this event';
        }
        return ucfirst(implode('; ', $reasons)) . '.';
    }

    private function varKey(string $teamNumber, string $eventFullName): string
    {
        return $teamNumber . '::' . $eventFullName;
    }
}
