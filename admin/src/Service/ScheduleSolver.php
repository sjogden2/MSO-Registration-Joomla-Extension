<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

/**
 * Constraint solver for self-schedule events (tech_docs/ADMIN.md, "Schedule Solver").
 *
 * Given teams, events, student participation, pre-assigned block events, capacity limits, team-number cutoffs
 * and pairing constraints, proposes (team, event) -> timeslot.
 *
 * Rules: capacity; cutoffs; paired teams overlap; a student's events (self-scheduled and block) are at least the
 * larger of their two passing times apart (clashes()).
 *
 * Allowed conflicts (plan U10; an event's `allowConflicts`, between two events when either allows it): the search
 * keeps every rule above; afterwards, each cell it could not place and that an allowed conflict lets in is placed in
 * the slot with the fewest conflicts (placeInConflict()). So a conflict is used only for an event that cannot be
 * placed otherwise, and the rest of the proposal is the same as without the setting.
 *
 * Objective: place as many (team, event) cells as possible, required events first (lexicographic: no number of
 * optional placements is worth one required placement). Preferences (sharing with a paired team, then more time
 * between a student's events up to GAP_PREFERENCE_CAP, then spreading teams over the slots) only order the
 * choices; they are not optimised.
 *
 * Search, in order:
 *   1. a greedy pass (the first dive of the search below); its result is the first incumbent;
 *   2. depth-first branch and bound over the cells (dynamic smallest-domain-first, forward checking), pruned
 *      by a lower bound on cells that must stay unplaced (empty domains + per-event capacity shortfall). It
 *      proves the best schedule optimal when it finishes, or when the best schedule meets the bound;
 *   3. when the search stops on its node budget without that proof: a repair pass (per-event augmenting paths,
 *      then moving one blocking teammate), which only ever adds placements.
 * The budget is counted in search nodes, not seconds, so identical input gives an identical proposal. The wall
 * clock is only a safety stop for slow servers: it ends the search with the best schedule found so far (not
 * proven, repaired as above). Only a stop before the first complete schedule is a timeout (timedOut: there is
 * no proposal then).
 *
 * Pure PHP; no Joomla dependencies — the admin model builds the input structure.
 */
class ScheduleSolver
{
    /** Safety stop in seconds (not the search budget); leaves room within a 30 s PHP time limit. */
    public const DEFAULT_TIME_BUDGET = 20.0;

    /**
     * Search nodes before the search stops trying to prove its best schedule and repairs instead: about 12 s for
     * 84 teams on the dev box (about 20,000 nodes/s). In measurements the best schedule was found by node 201,220.
     */
    public const DEFAULT_NODE_BUDGET = 250000;

    /** Calls the per-team bound may spend on one group of cells; a group over it adds 0 to the bound. */
    private const GROUP_NODE_CAP = 20000;

    /** Part of the Apply cache key: a proposal solved by another version of this class is solved again. */
    public const VERSION = 5;

    /** need(): the team needs the event / none of its students has it / its entry's show rule hides the question */
    public const NEEDED = 'needed';
    public const NO_STUDENT = 'no_student';
    public const NOT_SHOWN = 'not_shown';

    /** Spare minutes (beyond the passing time) up to which a larger gap between a student's events is preferred. */
    public const GAP_PREFERENCE_CAP = 30;

    private float $timeBudget;
    private int $nodeBudget;
    private float $deadline = 0.0;
    /** The root bounds' own stop (a share of the safety stop): an unfinished bound counts 0, still a lower bound. */
    private float $boundDeadline = 0.0;

    // ── search model (ints) ──
    private int $nVars = 0;
    /** @var string[] i => vkey */ private array $vk = [];
    /** @var int[] i => event index */ private array $vEv = [];
    /** @var int[][] i => global student ids */ private array $vStud = [];
    /** @var int[] i => weight (required events outweigh every optional one) */ private array $vW = [];
    /** @var int[] i => 0 pair-required, 1 required, 2 optional (search order only) */ private array $vTier = [];
    /** @var int[][] i => static domain (slot indices) */ private array $vDom = [];
    /** @var int[][] i => vars sharing a student */ private array $nb = [];
    /** @var array[] i => j => true, the same as a set */ private array $nbSet = [];
    /** @var int[][] i => vars it must overlap (pair-required) */ private array $partners = [];
    /** @var int[][] i => vars it prefers to overlap (other pair events) */ private array $hints = [];
    /** @var array[] e => k => [start, end, cap] */ private array $slots = [];
    /** @var int[] */ private array $evLen = [];
    /** @var int[] */ private array $evPass = [];
    /** @var int[] e => weight */ private array $evW = [];
    /** @var int[][][] e => k => vars with k in their static domain */ private array $slotVars = [];
    /** @var array[] sid => [[start, end, passing time], …] block events */ private array $sBlock = [];

    // ── search state ──
    private array $assign = [];   // i => -2 unassigned, -1 unplaced, k placed
    private array $blk = [];      // i => k => block count
    private array $dsize = [];    // i => feasible values left
    private array $used = [];     // e => k => placed
    private array $remCap = [];   // e => places left (PHP_INT_MAX when a slot is unlimited)
    private array $unas = [];     // e => unassigned vars
    private array $empty = [];    // e => unassigned vars with no value left
    private array $trail = [];
    private int $cur = 0;
    private int $best = PHP_INT_MAX;
    private array $bestAssign = [];
    private int $rootLb = 0;
    private int $rootLbCells = 0;
    private int $nodes = 0;
    private int $bestAtNode = 0;
    private bool $diving = true;
    private bool $stop = false;
    private bool $budgetHit = false;
    private bool $timedOut = false;
    private bool $clockStop = false;

    public function __construct(float $timeBudget = self::DEFAULT_TIME_BUDGET, int $nodeBudget = self::DEFAULT_NODE_BUDGET)
    {
        $this->timeBudget = $timeBudget;
        $this->nodeBudget = $nodeBudget;
    }

    /**
     * Solve and return a structured result.
     *
     * Expected input shape:
     *   events = [
     *     '<eventKey>' => [
     *       'fullName' => string,
     *       'length' => int (minutes),
     *       'passingTime' => int (minutes),
     *       'required' => bool (default true; optional events never cost a required placement),
     *       'timeslots' => [ [ 'startTime' => "Mon 09:00", 'startMin' => int,
     *                          'endMin' => int, 'capacity' => int (0 = unlimited) ], ... ],
     *     ],
     *   ]
     *   teams = [ '<teamNumber>' => [ 'students' => [ [ 'name' => string (unique in the team), 'events' => [fullName,...] ], ... ],
     *                                 'notShown' => [ '<eventKey>' => why (text), ... ] (optional: questions a show rule hides) ] ]
     *   blockedIntervalsByTeam = [ '<teamNumber>' => [ [ 'start' => int, 'end' => int, 'passingTime' => int (default 0),
     *                              'eventFullName' => string, 'startTime' => string (display only) ], ... ] ]
     *   cutoffs = [ [ 'maxTeamNumber' => int, 'latestStartMin' => int (minutes after midnight) ], ... ]
     *             (a team numbered <= maxTeamNumber may not start after latestStartMin on any day)
     *   pairings = [ [teamA, teamB], ... ]       (team numbers as strings)
     *   pairingRequiredEvents = [ fullName, ... ] (paired teams must share >= 1/4 of these events)
     *
     * Events are keyed by a unique eventKey (the SCHEDULE field id), so multi-phase events that share a
     * fullName are separate cells; participation, block events and pair events match on fullName.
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

        // ── 1. Cells: (team, event) the team needs (need()).
        $variables = [];
        foreach ($teams as $teamNumber => $team) {
            foreach ($events as $evKey => $ev) {
                $evFullName = (string) ($ev['fullName'] ?? '');
                $participatingStudents = $this->studentsWithEvent($team['students'], $evFullName);
                if (self::need($team, (string) $evKey, $ev) === self::NEEDED) {
                    $variables[$this->varKey((string) $teamNumber, (string) $evKey)] = [
                        'teamNumber' => (string) $teamNumber,
                        'eventKey' => (string) $evKey,
                        'eventFullName' => $evFullName,
                        'students' => $participatingStudents,
                        'required' => !array_key_exists('required', $ev) || !empty($ev['required']),
                    ];
                }
            }
        }

        // ── 2. Static domains: cutoff and block-event conflicts of the participating students.
        $domains = [];
        $conflicts = [];  // teamNumber => eventKey => reason
        foreach ($variables as $vkey => $v) {
            $ev = $events[$v['eventKey']];
            $cutoffMin = $this->cutoffForTeam($v['teamNumber'], $cutoffs);
            $blocked = $this->gatherStudentBlockedIntervals($v['students'], $blockedByTeam[$v['teamNumber']] ?? [],
                $teams[$v['teamNumber']]['students'] ?? [], $v['eventFullName']);
            $dom = [];
            $evPass = self::passingOf($ev);
            foreach ($ev['timeslots'] as $tsIdx => $ts) {
                $sStart = (int) $ts['startMin'];
                $sEnd = (int) $ts['endMin'];
                if ($cutoffMin !== null && $sStart % 1440 > $cutoffMin) continue;   // time of day: slots may carry a day
                foreach ($blocked as $bi) {
                    $g = max($evPass, self::passingOf($bi));
                    if ($sStart < $bi['end'] + $g && $bi['start'] < $sEnd + $g) continue 2;
                }
                $dom[] = $tsIdx;
            }
            if (!$dom) {
                $conflicts[$v['teamNumber']][$v['eventKey']] = $this->explainNoDomain($ev, $cutoffMin, $blocked);
                continue;
            }
            $domains[$vkey] = $dom;
        }

        [$pairConstraints, $pairingWarnings] = $this->buildPairConstraints($pairings, $requiredPairEvents, $events, $variables);

        // ── 3. Search, then repair when the search stopped without proving its result.
        $this->buildModel($events, $teams, $blockedByTeam, $variables, $domains, $pairConstraints, $pairings);
        $fixed = ['required' => 0, 'optional' => 0];
        foreach ($variables as $vkey => $v) {
            if (!isset($domains[$vkey])) $fixed[$v['required'] ? 'required' : 'optional']++;
        }
        $this->search();
        $this->timedOut = $this->timedOut || ($this->clockStop && !$this->bestAssign);
        $proven = !$this->timedOut && ($this->best <= $this->rootLb || !$this->stop);
        $repaired = 0;
        $assign = $this->bestAssign;
        if (!$proven && !$this->timedOut && $this->bestAssign) {
            $repaired = $this->repair($assign);
        }

        // ── 4. Output (team => eventKey => start time | null), checked by an independent rule check.
        $proposals = [];
        foreach ($teams as $teamNumber => $_) {
            foreach ($events as $evKey => $_ev) {
                $proposals[(string) $teamNumber][(string) $evKey] = null;
            }
        }
        foreach ($assign as $i => $k) {
            if ($k < 0) continue;
            $v = $variables[$this->vk[$i]];
            $proposals[$v['teamNumber']][$v['eventKey']] = $events[$v['eventKey']]['timeslots'][$k]['startTime'];
        }
        $inConflict = $this->placeInConflict($input, $variables, $pairConstraints, $proposals);
        foreach ($inConflict as $vkey => $_) {
            unset($conflicts[$variables[$vkey]['teamNumber']][$variables[$vkey]['eventKey']]);
        }
        $conflicts = array_filter($conflicts);
        if ($violations = self::violations($input, $proposals)) {
            throw new \LogicException('Schedule solver produced an invalid proposal: ' . implode(' ', array_slice($violations, 0, 5)));
        }
        // Allowed conflicts, under each of the two cells involved (a block event: under its one cell)
        $accepted = [];
        foreach (self::allowedConflicts($input, $proposals) as $c) {
            $accepted[$c['team']][$c['eventKey']][] = $c;
            if ($c['otherKey'] !== null) {
                $accepted[$c['team']][$c['otherKey']][] = ['eventKey' => $c['otherKey'], 'start' => $c['otherStart'], 'with' => $c['display']] + $c;
            }
        }
        foreach ($variables as $vkey => $v) {
            if ($proposals[$v['teamNumber']][$v['eventKey']] !== null || isset($conflicts[$v['teamNumber']][$v['eventKey']])) continue;
            $paired = false;
            foreach ($pairConstraints as $pc) {
                $paired = $paired || $pc['a'] === $vkey || $pc['b'] === $vkey;
            }
            $conflicts[$v['teamNumber']][$v['eventKey']] = 'No timeslot left: each is full or clashes with this team\'s other events (with passing time)'
                . ($paired ? ', or is too far from its paired team' : '') . '.';
        }

        $cellsAssigned = count($inConflict);
        foreach ($assign as $k) {
            if ($k >= 0) $cellsAssigned++;
        }
        $cellsInfeasible = 0;
        foreach ($conflicts as $row) {
            $cellsInfeasible += count($row);
        }

        return [
            'status' => $cellsInfeasible === 0 ? 'solved' : 'partial',
            'proposals' => $proposals,
            'conflicts' => $conflicts,
            'acceptedConflicts' => $accepted,
            'pairingWarnings' => $pairingWarnings,
            'stats' => [
                'teamsTotal' => count($teams),
                'cellsAssigned' => $cellsAssigned,
                'placedInConflict' => count($inConflict),   // U10: placed only thanks to an allowed conflict
                'cellsInfeasible' => $cellsInfeasible,
                // No schedule places more (required first); when false, up to cellsInfeasible - unplacedLowerBound more may fit.
                // Proven for schedules without conflicts: with events that allow them, more might fit by moving others
                'optimal' => $proven && $repaired === 0,
                'allowsConflicts' => (bool) array_filter($events, fn ($ev) => self::allows($ev)),
                'unplacedLowerBound' => $fixed['required'] + $fixed['optional'] + $this->rootLbCells,
                'nodes' => $this->nodes,
                'bestFoundAtNode' => $this->bestAtNode,
                'searchStopped' => $this->budgetHit || $this->clockStop || $this->timedOut,
                'repaired' => $repaired,
                'elapsedMs' => (int) round((microtime(true) - $start) * 1000),
                'timedOut' => $this->timedOut,
            ],
        ];
    }

    /**
     * Rule check of a proposal, independent of the search: every placed cell is a timeslot of its event, keeps the
     * team's cutoff, its students' other events (block events and placed events) are at least the larger of the two
     * passing times away, no timeslot is over capacity, and paired teams share at least a quarter of each
     * pairing-overlap event they both have.
     *
     * @return string[] one message per broken rule
     */
    public static function violations(array $input, array $proposals): array
    {
        return self::clashCheck($input, $proposals)['violations'];
    }

    /**
     * The clashes of a proposal that its events allow (U10), one per student and clash: [team, student, eventKey,
     * start, display (that cell, for messages), otherKey (the other event; null for a block event), otherStart, with
     * (what it clashes with), gap (minutes; negative = overlap), needed (passing time)]. violations() leaves them out.
     *
     * @return array[]
     */
    public static function allowedConflicts(array $input, array $proposals): array
    {
        return self::clashCheck($input, $proposals)['allowed'];
    }

    /** An event allows conflicts (U10; the SCHEDULE question's "Allow conflicts"). */
    public static function allows(array $ev): bool
    {
        return !empty($ev['allowConflicts']);
    }

    /** violations() and allowedConflicts() in one pass. @return array{violations: string[], allowed: array[]} */
    private static function clashCheck(array $input, array $proposals): array
    {
        $out = [];
        $allowed = [];
        $events = $input['events'] ?? [];
        $slotOf = function (string $evKey, string $start) use ($events): ?array {
            foreach ($events[$evKey]['timeslots'] ?? [] as $ts) {
                if ($ts['startTime'] === $start) return $ts;
            }
            return null;
        };
        $count = [];
        foreach ($proposals as $team => $byEvent) {
            $team = (string) $team;
            $busy = [];   // student => [[start, end, what, passing time]]
            foreach ($input['blockedIntervalsByTeam'][$team] ?? [] as $b) {
                foreach ($input['teams'][$team]['students'] ?? [] as $st) {
                    if (in_array($b['eventFullName'], $st['events'], true)) $busy[$st['name']][] = [(int) $b['start'], (int) $b['end'], 'block event ' . $b['eventFullName'], self::passingOf($b),
                        false, null, null, 'the block event ' . $b['eventFullName'] . (($b['startTime'] ?? '') !== '' ? ' at ' . $b['startTime'] : '')];
                }
            }
            foreach ($byEvent as $evKey => $start) {
                if ($start === null) continue;
                $evKey = (string) $evKey;
                $ts = $slotOf($evKey, (string) $start);
                if ($ts === null) {
                    $out[] = "team $team: $evKey has no timeslot $start.";
                    continue;
                }
                $count[$evKey][$start] = ($count[$evKey][$start] ?? 0) + 1;
                if ((int) $ts['capacity'] > 0 && $count[$evKey][$start] > (int) $ts['capacity']) {
                    $out[] = "$evKey $start is over capacity.";
                }
                foreach ($input['cutoffs'] ?? [] as $c) {
                    if ((int) $team > 0 && (int) $team <= (int) $c['maxTeamNumber'] && (int) $ts['startMin'] % 1440 > (int) $c['latestStartMin']) {
                        $out[] = "team $team: $evKey at $start is after its cutoff.";
                    }
                }
                $takers = array_filter($input['teams'][$team]['students'] ?? [], fn ($st) => in_array($events[$evKey]['fullName'], $st['events'], true));
                $need = self::need($input['teams'][$team] ?? [], $evKey, $events[$evKey]);
                if ($need === self::NO_STUDENT) {
                    $out[] = "team $team: placed in $evKey with no student registered.";
                } elseif ($need === self::NOT_SHOWN) {
                    $out[] = "team $team: placed in $evKey, which its show rule hides.";
                }
                $pass = self::passingOf($events[$evKey]);
                $allows = self::allows($events[$evKey]);
                $display = '"' . ($events[$evKey]['label'] ?? $evKey) . '" at ' . $start;
                foreach ($takers as $st) {
                    foreach ($busy[$st['name']] ?? [] as [$s, $e, $what, $otherPass, $otherAllows, $otherKey, $otherStart, $otherDisplay]) {
                        $gap = max($s - (int) $ts['endMin'], (int) $ts['startMin'] - $e);
                        $needed = max($pass, $otherPass);
                        if ($gap >= $needed) {
                            continue;
                        }
                        if ($allows || $otherAllows) {
                            $allowed[] = ['team' => $team, 'student' => (string) $st['name'], 'eventKey' => $evKey, 'start' => (string) $start,
                                'display' => $display, 'otherKey' => $otherKey, 'otherStart' => $otherStart, 'with' => $otherDisplay,
                                'gap' => $gap, 'needed' => $needed];
                        } elseif ($gap < 0) {
                            $out[] = "team $team: {$st['name']} in $evKey at $start overlaps $what.";
                        } else {
                            $out[] = "team $team: {$st['name']} in $evKey at $start is $gap min from $what; passing time needs $needed.";
                        }
                    }
                    $busy[$st['name']][] = [(int) $ts['startMin'], (int) $ts['endMin'], $evKey, $pass, $allows, $evKey, (string) $start, $display];
                }
            }
        }
        foreach ($input['pairings'] ?? [] as $pair) {
            foreach ($events as $evKey => $ev) {
                if (!in_array($ev['fullName'], $input['pairingRequiredEvents'] ?? [], true)) continue;
                $a = $proposals[(string) $pair[0]][$evKey] ?? null;
                $b = $proposals[(string) $pair[1]][$evKey] ?? null;
                if ($a === null || $b === null) continue;
                $ta = $slotOf((string) $evKey, $a);
                $tb = $slotOf((string) $evKey, $b);
                $ov = min((int) $ta['endMin'], (int) $tb['endMin']) - max((int) $ta['startMin'], (int) $tb['startMin']);
                if ((int) $ev['length'] <= 0 || 4 * $ov < (int) $ev['length']) {
                    $out[] = "pair {$pair[0]}+{$pair[1]}: $evKey at $a and $b share less than a quarter.";
                }
            }
        }

        return ['violations' => $out, 'allowed' => $allowed];
    }

    /**
     * Students whose block events overlap or are closer than the larger of the two passing times (#87). The block
     * schedule sets them, so the solver cannot fix them; the admin page lists them before the proposal.
     *
     * @return array[] [team, student, first, firstStart, second, secondStart, gap (minutes; negative = overlap), needed]
     */
    public static function blockClashes(array $input): array
    {
        $out = [];
        foreach ($input['teams'] ?? [] as $team => $t) {
            $blocks = $input['blockedIntervalsByTeam'][(string) $team] ?? [];
            usort($blocks, fn ($a, $b) => [(int) $a['start'], (string) $a['eventFullName']] <=> [(int) $b['start'], (string) $b['eventFullName']]);
            foreach ($t['students'] ?? [] as $st) {
                $mine = array_values(array_filter($blocks, fn ($b) => in_array($b['eventFullName'], $st['events'] ?? [], true)));
                for ($x = 0; $x < count($mine); $x++) {
                    for ($y = $x + 1; $y < count($mine); $y++) {
                        [$a, $b] = [$mine[$x], $mine[$y]];
                        $gap = max((int) $b['start'] - (int) $a['end'], (int) $a['start'] - (int) $b['end']);
                        $needed = max(self::passingOf($a), self::passingOf($b));
                        if ($gap >= $needed) continue;
                        $out[] = ['team' => (string) $team, 'student' => (string) $st['name'],
                            'first' => (string) $a['eventFullName'], 'firstStart' => (string) ($a['startTime'] ?? ''),
                            'second' => (string) $b['eventFullName'], 'secondStart' => (string) ($b['startTime'] ?? ''),
                            'gap' => $gap, 'needed' => $needed];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Whether a team needs an event: the one decision the search, the rule check, the apply plan and the grid read.
     * A question its show rule hides comes first (a hidden question has no answer, not even "Will not participate");
     * then a team needs the events its students have. Rules that decide which teams need which events belong here,
     * as inputs on the team (e.g. notShown); the search only sees the cells this leaves.
     */
    public static function need(array $team, string $evKey, array $ev): string
    {
        if (isset($team['notShown'][$evKey])) {
            return self::NOT_SHOWN;
        }
        foreach ($team['students'] ?? [] as $st) {
            if (in_array((string) ($ev['fullName'] ?? ''), $st['events'] ?? [], true)) {
                return self::NEEDED;
            }
        }

        return self::NO_STUDENT;
    }

    /** An event's or block event's passing time in minutes; missing or negative is 0 (one rule for every reader). */
    private static function passingOf(array $item): int
    {
        return max(0, (int) ($item['passingTime'] ?? 0));
    }

    // ── model ─────────────────────────────────────────────────────────────

    private function buildModel(array $events, array $teams, array $blockedByTeam, array $variables, array $domains, array $pairConstraints, array $pairings): void
    {
        $evIdx = [];
        $nOptional = 0;
        foreach ($domains as $vkey => $_) {
            if (!$variables[$vkey]['required']) $nOptional++;
        }
        $w = $nOptional + 1;   // a required cell outweighs all optional cells together
        foreach ($events as $evKey => $ev) {
            $e = count($evIdx);
            $evIdx[(string) $evKey] = $e;
            $this->evLen[$e] = (int) ($ev['length'] ?? 0);
            $this->evPass[$e] = self::passingOf($ev);
            $this->evW[$e] = (!array_key_exists('required', $ev) || !empty($ev['required'])) ? $w : 1;
            $this->slots[$e] = [];
            $this->remCap[$e] = 0;
            foreach ($ev['timeslots'] as $k => $ts) {
                $cap = (int) $ts['capacity'] > 0 ? (int) $ts['capacity'] : PHP_INT_MAX;
                $this->slots[$e][$k] = [(int) $ts['startMin'], (int) $ts['endMin'], $cap];
                $this->used[$e][$k] = 0;
                $this->slotVars[$e][$k] = [];
                $this->remCap[$e] = $cap === PHP_INT_MAX || $this->remCap[$e] === PHP_INT_MAX ? PHP_INT_MAX : $this->remCap[$e] + $cap;
            }
            $this->unas[$e] = 0;
            $this->empty[$e] = 0;
        }

        // Students: one id per (team, name)
        $sid = [];
        foreach ($teams as $teamNumber => $team) {
            foreach ($team['students'] as $st) {
                $id = $sid[$teamNumber . "\0" . $st['name']] = count($sid);
                $this->sBlock[$id] = [];
                foreach ($blockedByTeam[$teamNumber] ?? [] as $b) {
                    if (in_array($b['eventFullName'] ?? '', $st['events'] ?? [], true)) $this->sBlock[$id][] = [(int) $b['start'], (int) $b['end'], self::passingOf($b)];
                }
            }
        }

        $index = [];
        foreach ($domains as $vkey => $dom) {
            $v = $variables[$vkey];
            $i = $this->nVars++;
            $index[$vkey] = $i;
            $e = $evIdx[$v['eventKey']];
            $this->vk[$i] = $vkey;
            $this->vEv[$i] = $e;
            $this->vStud[$i] = array_map(fn ($name) => $sid[$v['teamNumber'] . "\0" . $name], $v['students']);
            $this->vW[$i] = $this->evW[$e];
            $this->vTier[$i] = $v['required'] ? 1 : 2;
            $this->vDom[$i] = $dom;
            $this->partners[$i] = [];
            $this->hints[$i] = [];
            $this->assign[$i] = -2;
            $this->blk[$i] = array_fill_keys($dom, 0);
            $this->dsize[$i] = count($dom);
            $this->unas[$e]++;
            foreach ($dom as $k) {
                $this->slotVars[$e][$k][] = $i;
            }
        }
        $byStudent = [];
        foreach ($this->vStud as $i => $studs) {
            foreach ($studs as $s) $byStudent[$s][] = $i;
        }
        for ($i = 0; $i < $this->nVars; $i++) {
            $n = [];
            foreach ($this->vStud[$i] as $s) {
                foreach ($byStudent[$s] as $j) {
                    if ($j !== $i) $n[$j] = true;
                }
            }
            $this->nb[$i] = array_keys($n);
            $this->nbSet[$i] = $n;
        }
        foreach ($pairConstraints as $pc) {
            if (!isset($index[$pc['a']], $index[$pc['b']])) continue;   // one of them cannot be placed at all
            [$a, $b] = [$index[$pc['a']], $index[$pc['b']]];
            $this->partners[$a][] = $b;
            $this->partners[$b][] = $a;
            $this->vTier[$a] = $this->vTier[$b] = 0;
        }
        foreach ($pairings as $pair) {
            if (count($pair) !== 2) continue;
            foreach ($events as $evKey => $_) {
                $a = $index[$this->varKey((string) $pair[0], (string) $evKey)] ?? null;
                $b = $index[$this->varKey((string) $pair[1], (string) $evKey)] ?? null;
                if ($a === null || $b === null || in_array($b, $this->partners[$a], true)) continue;
                $this->hints[$a][] = $b;
                $this->hints[$b][] = $a;
            }
        }
    }

    /** The two slots overlap in time (paired teams). */
    private function overlaps(int $e, int $k, int $f, int $l): bool
    {
        return $this->slots[$e][$k][0] < $this->slots[$f][$l][1] && $this->slots[$f][$l][0] < $this->slots[$e][$k][1];
    }

    /** One student cannot take both: they overlap or leave less than the larger of the two passing times between them. */
    private function clashes(int $e, int $k, int $f, int $l): bool
    {
        $g = $this->evPass[$e] > $this->evPass[$f] ? $this->evPass[$e] : $this->evPass[$f];

        return $this->slots[$e][$k][0] < $this->slots[$f][$l][1] + $g && $this->slots[$f][$l][0] < $this->slots[$e][$k][1] + $g;
    }

    /** Paired teams share at least a quarter of the event. */
    private function pairCompatible(int $e, int $k, int $l): bool
    {
        $ov = min($this->slots[$e][$k][1], $this->slots[$e][$l][1]) - max($this->slots[$e][$k][0], $this->slots[$e][$l][0]);

        return $this->evLen[$e] > 0 && 4 * $ov >= $this->evLen[$e];
    }

    // ── branch and bound ──────────────────────────────────────────────────

    private function search(): void
    {
        $now = microtime(true);
        $this->boundDeadline = $now + max(0.0, $this->deadline - $now) * 0.25;
        $this->rootLb = max($this->bound(), $this->eventMatchingBound(true), $this->teamBound(true));
        $this->rootLbCells = max($this->unweightedBound(), $this->eventMatchingBound(false), $this->teamBound(false));
        if (microtime(true) >= $this->deadline) {
            $this->timedOut = $this->stop = $this->clockStop = true;
            return;
        }
        $this->dfs();
    }

    /** Weighted cells that must stay unplaced from here: placed-null so far + per event, empty domains and the capacity shortfall. */
    private function bound(): int
    {
        $lb = $this->cur;
        foreach ($this->unas as $e => $unas) {
            $open = $unas - $this->empty[$e];
            $short = $this->remCap[$e] === PHP_INT_MAX ? 0 : max(0, $open - $this->remCap[$e]);
            $lb += $this->evW[$e] * ($this->empty[$e] + $short);
        }
        return $lb;
    }

    /**
     * Per event: its cells against its slots' capacities, each cell limited to its own slots (a b-matching, by
     * augmenting paths; team clashes and pairs ignored). The cells left over cannot all be placed.
     */
    private function eventMatchingBound(bool $weighted): int
    {
        $byEvent = [];
        for ($i = 0; $i < $this->nVars; $i++) {
            $byEvent[$this->vEv[$i]][] = $i;
        }
        $lb = 0;
        foreach ($byEvent as $e => $vars) {
            if (microtime(true) >= $this->boundDeadline) {
                break;   // the events not matched add 0
            }
            $at = [];   // k => cells matched to k
            $slotOf = [];
            $matched = 0;
            foreach ($vars as $i) {
                $seen = [];
                if ($this->matchCell($i, $e, $at, $slotOf, $seen)) $matched++;
            }
            $lb += ($weighted ? $this->evW[$e] : 1) * (count($vars) - $matched);
        }
        return $lb;
    }

    private function matchCell(int $i, int $e, array &$at, array &$slotOf, array &$seen): bool
    {
        foreach ($this->vDom[$i] as $k) {
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            if (count($at[$k] ?? []) < $this->slots[$e][$k][2]) {
                $at[$k][$i] = true;
                $slotOf[$i] = $k;
                return true;
            }
            foreach (array_keys($at[$k]) as $j) {
                unset($at[$k][$j]);
                if ($this->matchCell($j, $e, $at, $slotOf, $seen)) {
                    $at[$k][$i] = true;
                    $slotOf[$i] = $k;
                    return true;
                }
                $at[$k][$j] = true;
            }
        }
        return false;
    }

    /**
     * Per group of cells linked by shared students: the fewest of them that must stay unplaced because their
     * students' times clash (capacity and pairs ignored), by a small exhaustive search. A group whose search
     * exceeds its node cap counts 0, which is still a lower bound.
     */
    private function teamBound(bool $weighted): int
    {
        $group = array_fill(0, $this->nVars, -1);
        $lb = 0;
        for ($i = 0; $i < $this->nVars; $i++) {
            if ($group[$i] >= 0) continue;
            $members = [$i];
            $group[$i] = $i;
            for ($q = 0; $q < count($members); $q++) {
                foreach ($this->nb[$members[$q]] as $j) {
                    if ($group[$j] < 0) {
                        $group[$j] = $i;
                        $members[] = $j;
                    }
                }
            }
            if (count($members) < 2) continue;
            if (microtime(true) >= $this->boundDeadline) {
                break;   // the groups not searched add 0
            }
            // Per cell, its distinct start times (capacity is ignored here, so equal times are the same choice)
            $times = [];
            foreach ($members as $m) {
                $byStart = [];
                foreach ($this->vDom[$m] as $k) {
                    $byStart[$this->slots[$this->vEv[$m]][$k][0] . '-' . $this->slots[$this->vEv[$m]][$k][1]] ??= $k;
                }
                $times[$m] = array_values($byStart);
            }
            usort($members, fn ($a, $b) => count($times[$a]) <=> count($times[$b]));
            $best = PHP_INT_MAX;
            $nodes = 0;
            $chosen = [];
            $this->groupSearch($members, $times, 0, 0, $chosen, $best, $nodes, $weighted);
            if ($nodes <= self::GROUP_NODE_CAP) $lb += $best;
        }
        return $lb;
    }

    private function groupSearch(array $members, array $times, int $idx, int $cost, array &$chosen, int &$best, int &$nodes, bool $weighted): void
    {
        if (++$nodes > self::GROUP_NODE_CAP || $cost >= $best) return;
        if (($nodes & 255) === 0 && microtime(true) >= $this->boundDeadline) {
            $nodes = self::GROUP_NODE_CAP + 1;   // unfinished: this group adds 0 (the counter must stay an int)
            return;
        }
        if ($idx === count($members)) {
            $best = $cost;
            return;
        }
        $i = $members[$idx];
        $e = $this->vEv[$i];
        foreach ($times[$i] as $k) {
            foreach ($chosen as $j => $l) {
                if (isset($this->nbSet[$i][$j]) && $this->clashes($e, $k, $this->vEv[$j], $l)) continue 2;
            }
            $chosen[$i] = $k;
            $this->groupSearch($members, $times, $idx + 1, $cost, $chosen, $best, $nodes, $weighted);
            unset($chosen[$i]);
            if ($best === 0) return;
        }
        $this->groupSearch($members, $times, $idx + 1, $cost + ($weighted ? $this->vW[$i] : 1), $chosen, $best, $nodes, $weighted);
    }

    private function unweightedBound(): int
    {
        // At the root: cells no schedule can place, ignoring weights
        $n = 0;
        foreach ($this->unas as $e => $unas) {
            $open = $unas - $this->empty[$e];
            $n += $this->empty[$e] + ($this->remCap[$e] === PHP_INT_MAX ? 0 : max(0, $open - $this->remCap[$e]));
        }
        return $n;
    }

    private function dfs(): void
    {
        $this->nodes++;
        if (!$this->diving && $this->nodes > $this->nodeBudget) {
            $this->stop = $this->budgetHit = true;
            return;
        }
        if (($this->nodes & 1023) === 0 && microtime(true) >= $this->deadline) {
            $this->stop = $this->clockStop = true;   // a timeout only if no complete schedule was found yet
            return;
        }
        if ($this->bound() >= $this->best) {
            return;
        }
        $i = $this->pickVar();
        if ($i < 0) {   // every cell decided: a better schedule
            $this->best = $this->cur;
            $this->bestAssign = $this->assign;
            $this->bestAtNode = $this->nodes;
            $this->diving = false;
            if ($this->best <= $this->rootLb) $this->stop = true;   // proven optimal
            return;
        }
        if ($this->dsize[$i] > 0) {
            foreach ($this->orderedValues($i) as $k) {
                $mark = $this->place($i, $k);
                $this->dfs();
                $this->unplace($i, $k, $mark);
                if ($this->stop) return;
            }
        }
        $this->setUnplaced($i);
        $this->dfs();
        $this->unsetUnplaced($i);
    }

    /** A cell with nothing left first; then pair-required, required, optional; then fewest values left. */
    private function pickVar(): int
    {
        $best = -1;
        $bestKey = PHP_INT_MAX;
        for ($i = 0; $i < $this->nVars; $i++) {
            if ($this->assign[$i] !== -2) continue;
            if ($this->dsize[$i] === 0) return $i;
            $key = $this->vTier[$i] * 100000 + $this->dsize[$i];
            if ($key < $bestKey) {
                $bestKey = $key;
                $best = $i;
            }
        }
        return $best;
    }

    /**
     * Feasible values by preference: fewer paired-team misses; then more spare time (beyond the passing time, up to
     * GAP_PREFERENCE_CAP) between this event and the students' other events, block and placed; then the least used
     * slot; then time.
     */
    private function orderedValues(int $i): array
    {
        $e = $this->vEv[$i];
        $pass = $this->evPass[$e];
        $scored = [];
        foreach ($this->vDom[$i] as $k) {
            if ($this->blk[$i][$k] > 0) continue;
            [$s, $t] = $this->slots[$e][$k];
            $spare = self::GAP_PREFERENCE_CAP;
            foreach ($this->vStud[$i] as $sid) {
                foreach ($this->sBlock[$sid] as [$bs, $be, $bp]) {
                    $spare = min($spare, max($bs - $t, $s - $be) - max($pass, $bp));
                }
            }
            foreach ($this->nb[$i] as $j) {
                $l = $this->assign[$j];
                if ($l >= 0) {
                    $f = $this->vEv[$j];
                    [$js, $je] = $this->slots[$f][$l];
                    $spare = min($spare, max($js - $t, $s - $je) - max($pass, $this->evPass[$f]));
                }
            }
            $miss = 0;
            foreach ($this->hints[$i] as $j) {
                $l = $this->assign[$j];
                if ($l >= 0 ? !$this->overlaps($e, $k, $e, $l) : !$this->anyOverlap($e, $k, $this->vDom[$j])) $miss++;
            }
            $scored[] = [$miss, -$spare, $this->used[$e][$k], $k];
        }
        usort($scored, fn ($a, $b) => $a <=> $b);

        return array_column($scored, 3);
    }

    private function anyOverlap(int $e, int $k, array $dom): bool
    {
        foreach ($dom as $l) {
            if ($this->overlaps($e, $k, $e, $l)) return true;
        }
        return false;
    }

    private function block(int $j, int $l): void
    {
        if (++$this->blk[$j][$l] === 1 && --$this->dsize[$j] === 0) {
            $this->empty[$this->vEv[$j]]++;
        }
        $this->trail[] = [$j, $l];
    }

    private function place(int $i, int $k): int
    {
        $mark = count($this->trail);
        $e = $this->vEv[$i];
        $this->assign[$i] = $k;
        $this->unas[$e]--;
        $this->used[$e][$k]++;
        $cap = $this->slots[$e][$k][2];
        if ($cap !== PHP_INT_MAX) {
            $this->remCap[$e]--;
            if ($this->used[$e][$k] === $cap) {
                foreach ($this->slotVars[$e][$k] as $j) {
                    if ($this->assign[$j] === -2) $this->block($j, $k);
                }
            }
        }
        foreach ($this->nb[$i] as $j) {
            if ($this->assign[$j] !== -2) continue;
            $f = $this->vEv[$j];
            foreach ($this->vDom[$j] as $l) {
                if ($this->clashes($e, $k, $f, $l)) $this->block($j, $l);
            }
        }
        foreach ($this->partners[$i] as $j) {
            if ($this->assign[$j] !== -2) continue;
            foreach ($this->vDom[$j] as $l) {
                if (!$this->pairCompatible($e, $k, $l)) $this->block($j, $l);
            }
        }
        return $mark;
    }

    private function unplace(int $i, int $k, int $mark): void
    {
        while (count($this->trail) > $mark) {
            [$j, $l] = array_pop($this->trail);
            if (--$this->blk[$j][$l] === 0 && $this->dsize[$j]++ === 0) {
                $this->empty[$this->vEv[$j]]--;
            }
        }
        $e = $this->vEv[$i];
        $this->used[$e][$k]--;
        if ($this->slots[$e][$k][2] !== PHP_INT_MAX) $this->remCap[$e]++;
        $this->unas[$e]++;
        $this->assign[$i] = -2;
    }

    private function setUnplaced(int $i): void
    {
        $e = $this->vEv[$i];
        $this->assign[$i] = -1;
        $this->unas[$e]--;
        if ($this->dsize[$i] === 0) $this->empty[$e]--;
        $this->cur += $this->vW[$i];
    }

    private function unsetUnplaced(int $i): void
    {
        $e = $this->vEv[$i];
        $this->cur -= $this->vW[$i];
        if ($this->dsize[$i] === 0) $this->empty[$e]++;
        $this->unas[$e]++;
        $this->assign[$i] = -2;
    }

    // ── allowed conflicts (U10) ───────────────────────────────────────────

    /**
     * Cells the search left unplaced, placed where an allowed conflict lets them in: per cell (required first, then
     * in input order), the slot with room, within the team's cutoff and its paired team's quarter, whose clashes are
     * all allowed, with the fewest of them (then the least used slot, then the earliest). Nothing already placed
     * moves.
     *
     * @return array<string, true> the cells placed (vkey)
     */
    private function placeInConflict(array $input, array $variables, array $pairConstraints, array &$proposals): array
    {
        $events = $input['events'] ?? [];
        if (!array_filter($events, fn ($ev) => self::allows($ev))) {
            return [];
        }
        $used = [];
        foreach ($proposals as $byEvent) {
            foreach ($byEvent as $evKey => $start) {
                if ($start !== null) $used[$evKey][$start] = ($used[$evKey][$start] ?? 0) + 1;
            }
        }
        $open = array_filter($variables, fn ($v) => $proposals[$v['teamNumber']][$v['eventKey']] === null);
        uasort($open, fn ($a, $b) => (int) $b['required'] <=> (int) $a['required']);

        $placed = [];
        foreach ($open as $vkey => $v) {
            [$team, $evKey] = [$v['teamNumber'], $v['eventKey']];
            $ev = $events[$evKey];
            $cutoff = $this->cutoffForTeam($team, $input['cutoffs'] ?? []);
            $teamInput = ['events' => $events, 'teams' => [$team => $input['teams'][$team]],
                'blockedIntervalsByTeam' => [$team => $input['blockedIntervalsByTeam'][$team] ?? []]];
            $before = count(self::clashCheck($teamInput, [$team => $proposals[$team]])['allowed']);
            $best = null;
            foreach ($ev['timeslots'] as $ts) {
                $start = (string) $ts['startTime'];
                if ($cutoff !== null && (int) $ts['startMin'] % 1440 > $cutoff) continue;
                if ((int) $ts['capacity'] > 0 && ($used[$evKey][$start] ?? 0) >= (int) $ts['capacity']) continue;
                foreach ($pairConstraints as $pc) {
                    $partner = $pc['a'] === $vkey ? $pc['b'] : ($pc['b'] === $vkey ? $pc['a'] : null);
                    $other = $partner !== null ? $proposals[$variables[$partner]['teamNumber']][$evKey] : null;
                    if ($other === null) continue;
                    foreach ($ev['timeslots'] as $ots) {
                        if ($ots['startTime'] !== $other) continue;
                        $ov = min((int) $ts['endMin'], (int) $ots['endMin']) - max((int) $ts['startMin'], (int) $ots['startMin']);
                        if ((int) $ev['length'] <= 0 || 4 * $ov < (int) $ev['length']) continue 3;
                    }
                }
                $trial = $proposals[$team];
                $trial[$evKey] = $start;
                $check = self::clashCheck($teamInput, [$team => $trial]);
                if ($check['violations']) continue;
                $score = [count($check['allowed']) - $before, $used[$evKey][$start] ?? 0, (int) $ts['startMin']];
                if ($best === null || $score < $best[0]) {
                    $best = [$score, $start];
                }
            }
            if ($best !== null) {
                $proposals[$team][$evKey] = $best[1];
                $used[$evKey][$best[1]] = ($used[$evKey][$best[1]] ?? 0) + 1;
                $placed[$vkey] = true;
            }
        }

        return $placed;
    }

    // ── repair ────────────────────────────────────────────────────────────

    /**
     * Add placements to $assign without removing any: per event, augmenting paths (move teams of that event to
     * other slots to make room), then moving one teammate's event to free a student. Repeats while it helps.
     *
     * @return int placements added
     */
    private function repair(array &$assign): int
    {
        $used = [];
        foreach ($this->slots as $e => $slots) {
            foreach ($slots as $k => $_) $used[$e][$k] = 0;
        }
        foreach ($assign as $i => $k) {
            if ($k >= 0) $used[$this->vEv[$i]][$k]++;
        }
        $added = 0;
        do {
            $improved = false;
            for ($i = 0; $i < $this->nVars; $i++) {
                if ($assign[$i] !== -1) continue;
                $visited = [];
                if ($this->augment($i, $assign, $used, $visited)) {
                    $added++;
                    $improved = true;
                } elseif ($this->moveTeammate($i, $assign, $used)) {
                    $added++;
                    $improved = true;
                }
            }
        } while ($improved && microtime(true) < $this->deadline + 5.0);   // passes are short; a few after a clock stop

        return $added;
    }

    /** Free of this team's other placed events and compatible with placed paired teams. */
    private function fits(int $i, int $k, array $assign, int $ignore = -1): bool
    {
        $e = $this->vEv[$i];
        foreach ($this->nb[$i] as $j) {
            if ($j !== $ignore && $assign[$j] >= 0 && $this->clashes($e, $k, $this->vEv[$j], $assign[$j])) return false;
        }
        foreach ($this->partners[$i] as $j) {
            if ($assign[$j] >= 0 && !$this->pairCompatible($e, $k, $assign[$j])) return false;
        }
        return true;
    }

    /** Kuhn's augmenting path within one event: give $i a slot, moving other teams of the event if that makes room. */
    private function augment(int $i, array &$assign, array &$used, array &$visited): bool
    {
        $e = $this->vEv[$i];
        foreach ($this->vDom[$i] as $k) {
            if ($k === $assign[$i] || isset($visited[$k]) || !$this->fits($i, $k, $assign)) continue;
            $visited[$k] = true;
            if ($used[$e][$k] < $this->slots[$e][$k][2]) {
                $this->moveTo($i, $k, $assign, $used);
                return true;
            }
            foreach ($this->slotVars[$e][$k] as $j) {
                // Paired teams are not moved (their partner's slot depends on theirs)
                if ($assign[$j] === $k && !$this->partners[$j] && $this->augment($j, $assign, $used, $visited)) {
                    $this->moveTo($i, $k, $assign, $used);
                    return true;
                }
            }
        }
        return false;
    }

    /** Place unplaced $i by moving the one teammate event in its way to another slot with room. */
    private function moveTeammate(int $i, array &$assign, array &$used): bool
    {
        $e = $this->vEv[$i];
        foreach ($this->vDom[$i] as $k) {
            if ($used[$e][$k] >= $this->slots[$e][$k][2]) continue;
            $blockers = [];
            foreach ($this->nb[$i] as $j) {
                if ($assign[$j] >= 0 && $this->clashes($e, $k, $this->vEv[$j], $assign[$j])) $blockers[] = $j;
            }
            if (count($blockers) !== 1 || $this->partners[$blockers[0]]) continue;
            $j = $blockers[0];
            $f = $this->vEv[$j];
            $assign[$i] = $k;   // try $j's other slots with $i in place
            foreach ($this->vDom[$j] as $l) {
                if ($l === $assign[$j] || $used[$f][$l] >= $this->slots[$f][$l][2] || !$this->fits($j, $l, $assign)) continue;
                if (!$this->fits($i, $k, $assign, $j)) break;
                $assign[$i] = -1;
                $this->moveTo($j, $l, $assign, $used);
                $this->moveTo($i, $k, $assign, $used);
                return true;
            }
            $assign[$i] = -1;
        }
        return false;
    }

    private function moveTo(int $i, int $k, array &$assign, array &$used): void
    {
        $e = $this->vEv[$i];
        if ($assign[$i] >= 0) $used[$e][$assign[$i]]--;
        $assign[$i] = $k;
        $used[$e][$k]++;
    }

    // ── input helpers ─────────────────────────────────────────────────────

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
            $reasons[] = 'all slots conflict with a pre-assigned block event, or its passing time, for a participating student';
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
