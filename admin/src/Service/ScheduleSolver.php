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
     *       'required' => bool (default true; non-required events fill only
     *                          leftover slots and never displace a required event),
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
     *   cutoffs = [ [ 'maxTeamNumber' => int, 'latestStartMin' => int (minutes after midnight) ], ... ]
     *             (a team numbered <= maxTeamNumber may not start after latestStartMin on any day)
     *   pairings = [ [teamA, teamB], ... ]       (team numbers as strings)
     *   pairingRequiredEvents = [ fullName, ... ]
     * 
     * Events are keyed by a unique eventKey (typically the SCHEDULE field ID),
     * so multi-phase events that share a fullName each get their own variable.
     * Student participation, block-event conflicts, and pair-required-events
     * all match against the event's fullName (since that is what the student
     * checkbox field stores), but identity/uniqueness is tracked by eventKey.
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

        // ── 1. Build variables: (teamNumber, eventKey) where team has at least
        //       one student doing that event (matched by fullName).
        $variables = [];
        foreach ($teams as $teamNumber => $team) {
            foreach ($events as $evKey => $ev) {
                $evFullName = (string) ($ev['fullName'] ?? '');
                $participatingStudents = [];
                foreach ($team['students'] as $st) {
                    if (in_array($evFullName, $st['events'], true)) {
                        $participatingStudents[] = $st['name'];
                    }
                }
                if (!empty($participatingStudents)) {
                    $variables[$this->varKey($teamNumber, (string) $evKey)] = [
                        'teamNumber' => (string) $teamNumber,
                        'eventKey' => (string) $evKey,
                        'eventFullName' => $evFullName,
                        'students' => $participatingStudents,
                        'required' => !array_key_exists('required', $ev) || !empty($ev['required']),
                    ];
                }
            }
        }

        // ── 2. Build initial domains: prune by cutoff + block-event conflicts.
        $domains = [];
        $conflicts = [];  // teamNumber => eventKey => reason string

        foreach ($variables as $vkey => $v) {
            $teamNumber = $v['teamNumber'];
            $evKey = $v['eventKey'];
            $evFullName = $v['eventFullName'];
            $ev = $events[$evKey];

            $cutoffMin = $this->cutoffForTeam($teamNumber, $cutoffs);
            $studentBlockedIntervals = $this->gatherStudentBlockedIntervals(
                $v['students'],
                $blockedByTeam[$teamNumber] ?? [],
                $teams[$teamNumber]['students'] ?? [],
                $evFullName
            );

            $dom = [];
            foreach ($ev['timeslots'] as $tsIdx => $ts) {
                $sStart = (int) $ts['startMin'];
                $sEnd = (int) $ts['endMin'];

                if ($cutoffMin !== null && $sStart % 1440 > $cutoffMin) continue;   // time of day: slots may carry a day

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
                $conflicts[$teamNumber][$evKey] = $this->explainNoDomain($ev, $cutoffMin, $studentBlockedIntervals);
                continue;
            }

            $domains[$vkey] = $dom;
        }

        // ── 3. Pairing groups: one constraint per pair per matching event phase.
        [$pairConstraints, $pairingWarnings] = $this->buildPairConstraints(
            $pairings,
            $requiredPairEvents,
            $events,
            $variables
        );

        $varOrder = $this->orderVariables($domains, $variables, $pairConstraints);

        // ── 4. Backtracking search.
        $assignment = [];  // vkey => timeslot index
        $capacityLeft = [];  // evKey => tsIdx => remaining
        $slotUsage = [];    // evKey => tsIdx => teams currently placed (for load-balancing)
        foreach ($events as $evKey => $ev) {
            foreach ($ev['timeslots'] as $tsIdx => $ts) {
                $cap = (int) $ts['capacity'];
                $capacityLeft[$evKey][$tsIdx] = $cap > 0 ? $cap : PHP_INT_MAX;
                $slotUsage[$evKey][$tsIdx] = 0;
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
            'slotUsage' => &$slotUsage,
            'studentIntervals' => $studentIntervals,
            'pairConstraints' => $pairConstraints,
            'requiredPairEvents' => $requiredPairEvents,
            'pairings' => $pairings,
        ];

        // backtrack() returns false only when it hit the deadline (it unwinds every placement then)
        $completed = $this->backtrack($varOrder, 0, $assignment, $context, $conflicts);

        // ── 5. Assemble output. Keys: teamNumber => eventKey => value.
        $proposals = [];
        foreach ($teams as $teamNumber => $_) {
            foreach ($events as $evKey => $_ev) {
                $proposals[(string) $teamNumber][(string) $evKey] = null;
            }
        }
        foreach ($assignment as $vkey => $tsIdx) {
            $v = $variables[$vkey];
            $proposals[$v['teamNumber']][$v['eventKey']] =
                $events[$v['eventKey']]['timeslots'][$tsIdx]['startTime'];
        }

        // Any variable that was neither assigned nor already in conflicts is infeasible.
        foreach ($variables as $vkey => $v) {
            if (isset($assignment[$vkey])) continue;
            if (isset($conflicts[$v['teamNumber']][$v['eventKey']])) continue;
            $conflicts[$v['teamNumber']][$v['eventKey']] =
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
                'timedOut' => !$completed,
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
        $evKey = $v['eventKey'];
        $students = $v['students'];

        if (!isset($context['domains'][$vkey])) {
            return $this->backtrack($varOrder, $idx + 1, $assignment, $context, $conflicts);
        }

        $candidates = $this->orderDomainValues(
            $context['domains'][$vkey],
            $context['events'][$evKey],
            $students,
            $context['studentIntervals'][$teamNumber] ?? [],
            $teamNumber,
            $evKey,
            $v['eventFullName'],
            $context
        );

        foreach ($candidates as $tsIdx) {
            if ($context['capacityLeft'][$evKey][$tsIdx] <= 0) continue;

            $ts = $context['events'][$evKey]['timeslots'][$tsIdx];
            $sStart = (int) $ts['startMin'];
            $sEnd = (int) $ts['endMin'];

            if (!$this->studentsFree($students, $context['studentIntervals'][$teamNumber] ?? [], $sStart, $sEnd)) {
                continue;
            }

            if (!$this->pairOk($vkey, $tsIdx, $assignment, $context)) {
                continue;
            }

            $assignment[$vkey] = $tsIdx;
            $context['capacityLeft'][$evKey][$tsIdx]--;
            $context['slotUsage'][$evKey][$tsIdx]++;
            $added = [];
            foreach ($students as $stName) {
                $context['studentIntervals'][$teamNumber][$stName][] = ['start' => $sStart, 'end' => $sEnd];
                $added[] = $stName;
            }

            if ($this->backtrack($varOrder, $idx + 1, $assignment, $context, $conflicts)) {
                return true;
            }

            unset($assignment[$vkey]);
            $context['capacityLeft'][$evKey][$tsIdx]++;
            $context['slotUsage'][$evKey][$tsIdx]--;
            foreach ($added as $stName) {
                array_pop($context['studentIntervals'][$teamNumber][$stName]);
            }

            if (microtime(true) >= $this->deadline) return false;
        }

        $conflicts[$teamNumber][$evKey] = 'No feasible timeslot once other teams were placed (capacity or student conflict).';

        $result = $this->backtrack($varOrder, $idx + 1, $assignment, $context, $conflicts);

        if (!$result) {
            unset($conflicts[$teamNumber][$evKey]);
            if (empty($conflicts[$teamNumber])) unset($conflicts[$teamNumber]);
        }

        return $result;
    }

    /**
     * Order domain values by soft cost (passing-time overlap + non-required pair hints).
     * Lower cost first.
     */
    private function orderDomainValues(array $tsIndexes, array $ev, array $students, array $teamStudentIntervals, string $teamNumber, string $evKey, string $evFullName, array $context): array
    {
        $passing = (int) $ev['passingTime'];
        $scored = [];
        foreach ($tsIndexes as $tsIdx) {
            $ts = $ev['timeslots'][$tsIdx];
            $sStart = (int) $ts['startMin'];
            $sEnd = (int) $ts['endMin'];
            $cost = 0;

            $padStart = $sStart - $passing;
            $padEnd = $sEnd + $passing;
            foreach ($students as $stName) {
                foreach ($teamStudentIntervals[$stName] ?? [] as $iv) {
                    if ($padStart < $iv['end'] && $iv['start'] < $padEnd) {
                        $cost += 1;
                    }
                }
            }

            $cost += $this->pairSharingHintCost($teamNumber, $evKey, $evFullName, $tsIdx, $ev, $context);

            $usage = $context['slotUsage'][$evKey][$tsIdx] ?? 0;
            $scored[] = [$cost, $usage, $tsIdx];
        }

        usort($scored, function ($a, $b) {
            if ($a[0] !== $b[0]) return $a[0] <=> $b[0];
            if ($a[1] !== $b[1]) return $a[1] <=> $b[1];
            return $a[2] <=> $b[2];
        });

        return array_map(fn ($r) => $r[2], $scored);
    }

    private function pairSharingHintCost(string $teamNumber, string $evKey, string $evFullName, int $tsIdx, array $ev, array $context): int
    {
        $cost = 0;
        $required = in_array($evFullName, $context['requiredPairEvents'], true);
        if ($required) return 0;  // hard constraint covers it

        foreach ($context['pairings'] as $pair) {
            if (!in_array($teamNumber, $pair, true)) continue;
            $partner = $pair[0] === $teamNumber ? $pair[1] : $pair[0];
            $partnerKey = $this->varKey($partner, $evKey);
            if (!isset($context['variables'][$partnerKey])) continue;
            if (!isset($context['domains'][$partnerKey])) continue;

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
            $evKey = $v['eventKey'];
            $ev = $context['events'][$evKey];
            $my = $ev['timeslots'][$tsIdx];
            $their = $ev['timeslots'][$assignment[$otherKey]];

            // Require ≥25% overlap of the event length. Slots for the same event
            // share a length, so overlap = length - |startDiff|.
            $overlap = min((int) $my['endMin'], (int) $their['endMin'])
                     - max((int) $my['startMin'], (int) $their['startMin']);
            $length = (int) ($ev['length'] ?? 0);
            if ($length <= 0 || $overlap * 4 < $length) {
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

    private function orderVariables(array $domains, array $variables, array $pairConstraints): array
    {
        $keys = array_keys($domains);

        $pairSet = [];
        foreach ($pairConstraints as $pc) {
            $pairSet[$pc['a']] = true;
            $pairSet[$pc['b']] = true;
        }

        // Tier 0: pair-required variables — hardest constraints, seat first.
        // Tier 1: required-field variables.
        // Tier 2: non-required-field variables — fill only leftover slots so
        //         they cannot displace a required event from its capacity or a
        //         participating student's interval.
        usort($keys, function ($a, $b) use ($domains, $variables, $pairSet) {
            $ta = isset($pairSet[$a]) ? 0 : (!empty($variables[$a]['required']) ? 1 : 2);
            $tb = isset($pairSet[$b]) ? 0 : (!empty($variables[$b]['required']) ? 1 : 2);
            if ($ta !== $tb) return $ta <=> $tb;
            $da = count($domains[$a]);
            $db = count($domains[$b]);
            if ($da !== $db) return $da <=> $db;
            return strcmp($a, $b);
        });

        return $keys;
    }

    /**
     * For each (pair × required-event-fullName), create one constraint per
     * matching event phase. Multiple SCHEDULE fields sharing a fullName each
     * get their own constraint — teams paired on "Bridging the Gap" must
     * overlap in every phase of that event they both participate in.
     */
    private function buildPairConstraints(array $pairings, array $requiredEvents, array $events, array $variables): array
    {
        $constraints = [];
        $warnings = [];

        // fullName => [eventKey, ...]
        $byFullName = [];
        foreach ($events as $evKey => $ev) {
            $fn = (string) ($ev['fullName'] ?? '');
            if ($fn === '') continue;
            $byFullName[$fn][] = (string) $evKey;
        }

        foreach ($pairings as $pair) {
            if (count($pair) !== 2) continue;
            [$a, $b] = [(string) $pair[0], (string) $pair[1]];

            foreach ($requiredEvents as $evFullName) {
                if (empty($byFullName[$evFullName])) {
                    $warnings[] = "Required pair event '$evFullName' not present on the schedule.";
                    continue;
                }
                foreach ($byFullName[$evFullName] as $evKey) {
                    $aKey = $this->varKey($a, $evKey);
                    $bKey = $this->varKey($b, $evKey);
                    if (!isset($variables[$aKey]) || !isset($variables[$bKey])) {
                        continue;
                    }
                    $constraints[] = ['a' => $aKey, 'b' => $bKey, 'eventKey' => $evKey];
                }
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

    private function gatherStudentBlockedIntervals(array $participatingStudentNames, array $teamBlocked, array $teamFullStudents, string $evFullName): array
    {
        // Only include block-event intervals where at least one of the students
        // competing in this self-schedule event ($evFullName) also participates
        // in the block event. A block event involving different students on the
        // team does not constrain the participating students' availability.
        $studentEvents = [];
        foreach ($teamFullStudents as $st) {
            $studentEvents[$st['name']] = $st['events'] ?? [];
        }

        $out = [];
        foreach ($teamBlocked as $bi) {
            $beName = (string) ($bi['eventFullName'] ?? '');
            foreach ($participatingStudentNames as $stName) {
                if ($beName !== '' && in_array($beName, $studentEvents[$stName] ?? [], true)) {
                    $out[] = $bi;
                    break;
                }
            }
        }
        return $out;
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
        if (!empty($ev['allSlotsFull'])) {
            return 'Every timeslot is already taken by entries the solver does not schedule.';
        }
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

    private function varKey(string $teamNumber, string $eventKey): string
    {
        return $teamNumber . '::' . $eventKey;
    }
}
