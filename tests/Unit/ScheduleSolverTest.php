<?php

use Joomla\Component\Regforms\Administrator\Model\SchedulesolverModel;
use Joomla\Component\Regforms\Administrator\Service\ScheduleSolver;
use Joomla\Component\Regforms\Administrator\Service\SolverConfig;
use Joomla\Component\Regforms\Site\Service\PairRule;
use PHPUnit\Framework\TestCase;

/**
 * The Schedule Solver on small fixed inputs (admin/src/Service/ScheduleSolver.php), the apply plan, and the
 * solver settings' save checks. The solver is a heuristic search: these tests pin the rules every proposal
 * must keep, not that it finds the most placements.
 */
class ScheduleSolverTest extends TestCase
{
    /** An event: slots as "HH:MM" or "Day HH:MM" => capacity. */
    private static function event(string $name, int $length, array $slots, bool $required = true, int $passingTime = 0): array
    {
        $days = ['Mon' => 0, 'Sat' => 5];
        $ts = [];
        foreach ($slots as $start => $cap) {
            [$day, $time] = str_contains($start, ' ') ? explode(' ', $start) : ['', $start];
            [$h, $m] = array_map('intval', explode(':', $time));
            $min = ($day ? $days[$day] * 1440 : 0) + $h * 60 + $m;
            $ts[] = ['startTime' => $start, 'startMin' => $min, 'endMin' => $min + $length, 'capacity' => $cap];
        }

        return ['fullName' => $name, 'length' => $length, 'passingTime' => $passingTime, 'required' => $required, 'timeslots' => $ts];
    }

    /** A team: student name => events. */
    private static function team(array $students): array
    {
        $out = [];
        foreach ($students as $name => $events) {
            $out[] = ['name' => $name, 'events' => $events];
        }

        return ['students' => $out];
    }

    private static function solve(array $input): array
    {
        return (new ScheduleSolver(5.0))->solve($input);
    }

    public function testCapacityIsRespectedAndZeroMeansUnlimited(): void
    {
        $r = self::solve([
            'events' => ['oa' => self::event('Oral', 15, ['09:00' => 1, '09:20' => 1]), 'wa' => self::event('Written', 15, ['10:00' => 0])],
            'teams' => ['1' => self::team(['A' => ['Oral', 'Written']]), '2' => self::team(['B' => ['Oral', 'Written']])],
        ]);
        $this->assertSame('solved', $r['status']);
        $oral = [$r['proposals'][1]['oa'], $r['proposals'][2]['oa']];
        sort($oral);
        $this->assertSame(['09:00', '09:20'], $oral);
        $this->assertSame(['10:00', '10:00'], [$r['proposals'][1]['wa'], $r['proposals'][2]['wa']]);
    }

    public function testFullEventLeavesTheLastTeamUnplacedWithAReason(): void
    {
        $r = self::solve([
            'events' => ['oa' => self::event('Oral', 15, ['09:00' => 1])],
            'teams' => ['1' => self::team(['A' => ['Oral']]), '2' => self::team(['B' => ['Oral']])],
        ]);
        $this->assertSame('partial', $r['status']);
        $this->assertSame(1, $r['stats']['cellsAssigned']);
        $this->assertSame(1, $r['stats']['cellsInfeasible']);
        $unplaced = isset($r['conflicts'][1]) ? 1 : 2;
        $this->assertSame('No timeslot left: each is full or clashes with this team\'s other events (with passing time).', $r['conflicts'][$unplaced]['oa']);
        $this->assertTrue($r['stats']['optimal'], 'one place for two teams: one unplaced is the best there is');
        $this->assertSame(1, $r['stats']['unplacedLowerBound']);
    }

    public function testAStudentIsNeverInTwoEventsAtOnceButTeammatesMayBe(): void
    {
        $events = ['e1' => self::event('One', 30, ['09:00' => 0]), 'e2' => self::event('Two', 30, ['09:15' => 0, '09:30' => 0])];
        $same = self::solve(['events' => $events, 'teams' => ['1' => self::team(['A' => ['One', 'Two']])]]);
        $this->assertSame('09:30', $same['proposals'][1]['e2']);
        // Different students: the earliest slot is free for each
        $apart = self::solve(['events' => $events, 'teams' => ['1' => self::team(['A' => ['One'], 'B' => ['Two']])]]);
        $this->assertSame('09:15', $apart['proposals'][1]['e2']);
    }

    public function testBlockEventsBlockOnlyTheStudentsRegisteredForThem(): void
    {
        $input = [
            'events' => ['e' => self::event('Self', 20, ['09:00' => 0, '10:00' => 0])],
            'blockedIntervalsByTeam' => ['1' => [['start' => 540, 'end' => 570, 'eventFullName' => 'Block']]],
        ];
        $in = self::solve($input + ['teams' => ['1' => self::team(['A' => ['Self', 'Block']])]]);
        $this->assertSame('10:00', $in['proposals'][1]['e']);
        $notIn = self::solve($input + ['teams' => ['1' => self::team(['A' => ['Self'], 'B' => ['Block']])]]);
        $this->assertSame('09:00', $notIn['proposals'][1]['e']);
    }

    /**
     * Passing time is a rule (#88): two events of one student are at least the larger of their two passing times
     * apart. One runs 09:00-09:30; Two's only slot, 09:30, leaves no time, so one of them stays unplaced.
     */
    public function testPassingTimeBetweenAStudentsEventsIsARule(): void
    {
        foreach ([[0, 0, 2], [10, 0, 1], [0, 10, 1], [10, 10, 1]] as [$p1, $p2, $placed]) {
            $events = ['e1' => self::event('One', 30, ['09:00' => 0], true, $p1), 'e2' => self::event('Two', 30, ['09:30' => 0], true, $p2)];
            $r = self::solve(['events' => $events, 'teams' => ['1' => self::team(['A' => ['One', 'Two']])]]);
            $this->assertSame($placed, $r['stats']['cellsAssigned'], "passing times $p1/$p2");
            $this->assertTrue($r['stats']['optimal'], "passing times $p1/$p2");
            // Teammates are not held to each other's passing time
            $apart = self::solve(['events' => $events, 'teams' => ['1' => self::team(['A' => ['One'], 'B' => ['Two']])]]);
            $this->assertSame(2, $apart['stats']['cellsAssigned'], "passing times $p1/$p2, two students");
        }
    }

    /** A block event's passing time counts too, and the larger of the two passing times applies (#88). */
    public function testPassingTimeAroundBlockEventsIsARule(): void
    {
        foreach ([[10, 0, '09:30', null], [0, 10, '09:30', null], [0, 0, '09:30', '09:30'], [10, 10, '09:40', '09:40'], [10, 10, '08:20', '08:20'], [10, 10, '08:25', null]] as [$blockPass, $selfPass, $slot, $want]) {
            $r = self::solve([
                'events' => ['e' => self::event('Self', 30, [$slot => 0], true, $selfPass)],
                'teams' => ['1' => self::team(['A' => ['Self', 'Block']])],
                'blockedIntervalsByTeam' => ['1' => [['start' => 540, 'end' => 570, 'passingTime' => $blockPass, 'eventFullName' => 'Block']]],
            ]);
            $this->assertSame($want, $r['proposals'][1]['e'], "block passing $blockPass, event passing $selfPass, slot $slot");
            if ($want === null) {
                $this->assertSame('All slots conflict with a pre-assigned block event, or its passing time, for a participating student.', $r['conflicts'][1]['e']);
            }
        }
    }

    /**
     * A negative passing time (the editors can save one) counts as 0 everywhere. Before, the search used it and the
     * rule check did not: two events overlapping by less than it were placed, and the solve threw (HTTP 500), while
     * block events overlapping that way were not listed as clashing (independent review of 1.20.0).
     */
    public function testANegativePassingTimeCountsAsZero(): void
    {
        $r = self::solve([
            'events' => ['e1' => self::event('One', 30, ['09:00' => 0], true, -10), 'e2' => self::event('Two', 30, ['09:25' => 0, '09:30' => 0], true, -10)],
            'teams' => ['1' => self::team(['A' => ['One', 'Two', 'Blk']])],
            'blockedIntervalsByTeam' => ['1' => [['start' => 600, 'end' => 630, 'passingTime' => -10, 'eventFullName' => 'Blk']]],
        ]);
        $this->assertSame(['e1' => '09:00', 'e2' => '09:30'], $r['proposals'][1]);
        $clashes = ScheduleSolver::blockClashes([
            'teams' => ['1' => self::team(['A' => ['X', 'Y']])],
            'blockedIntervalsByTeam' => ['1' => [['start' => 540, 'end' => 570, 'passingTime' => -10, 'eventFullName' => 'X'],
                ['start' => 565, 'end' => 595, 'passingTime' => -10, 'eventFullName' => 'Y']]],
        ]);
        $this->assertSame([-5, 0], [$clashes[0]['gap'] ?? null, $clashes[0]['needed'] ?? null], 'the overlap is listed');
    }

    public function testTheRuleCheckReportsMissingPassingTime(): void
    {
        $input = [
            'events' => ['e1' => self::event('One', 30, ['09:00' => 0], true, 10), 'e2' => self::event('Two', 30, ['09:35' => 0, '10:00' => 0])],
            'teams' => ['1' => self::team(['A' => ['One', 'Two', 'Block']])],
            'blockedIntervalsByTeam' => ['1' => [['start' => 640, 'end' => 670, 'passingTime' => 15, 'eventFullName' => 'Block']]],
        ];
        $this->assertSame(['team 1: A in e2 at 09:35 is 5 min from e1; passing time needs 10.'],
            ScheduleSolver::violations($input, ['1' => ['e1' => '09:00', 'e2' => '09:35']]));
        $this->assertSame(['team 1: A in e2 at 10:00 is 10 min from block event Block; passing time needs 15.'],
            ScheduleSolver::violations($input, ['1' => ['e1' => '09:00', 'e2' => '10:00']]));
    }

    /** #87: students whose block events overlap, or leave less than the passing time between them. */
    public function testBlockEventsThatClashForAStudentAreListed(): void
    {
        $block = fn (string $name, int $start, int $pass) => ['start' => $start, 'end' => $start + 30, 'passingTime' => $pass, 'eventFullName' => $name, 'startTime' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60)];
        $clashes = ScheduleSolver::blockClashes([
            'teams' => [
                '23' => self::team(['A' => ['Arthropods', 'Rock Hound'], 'B' => ['Arthropods']]),
                '7' => self::team(['C' => ['Arthropods', 'Rock Hound', 'Codebusters']]),
            ],
            'blockedIntervalsByTeam' => [
                '23' => [$block('Arthropods', 660, 10), $block('Rock Hound', 660, 10)],
                '7' => [$block('Arthropods', 600, 0), $block('Rock Hound', 635, 10), $block('Codebusters', 720, 10)],
            ],
        ]);
        $this->assertSame([
            ['team' => '23', 'student' => 'A', 'first' => 'Arthropods', 'firstStart' => '11:00', 'second' => 'Rock Hound', 'secondStart' => '11:00', 'gap' => -30, 'needed' => 10],
            ['team' => '7', 'student' => 'C', 'first' => 'Arthropods', 'firstStart' => '10:00', 'second' => 'Rock Hound', 'secondStart' => '10:35', 'gap' => 5, 'needed' => 10],
        ], $clashes);
    }

    /**
     * #89: among the slots that keep the rules, the solver prefers the one leaving the student more time beyond the
     * passing time, up to 30 minutes; past that, slots are equal and the least used, then the earliest, is taken.
     */
    public function testLargerGapsArePreferredUpToHalfAnHour(): void
    {
        $solveWith = fn (array $slots, array $students) => self::solve([
            'events' => ['e' => self::event('Self', 30, $slots, true, 10)],
            'teams' => ['1' => self::team($students)],
            'blockedIntervalsByTeam' => ['1' => [['start' => 540, 'end' => 570, 'passingTime' => 10, 'eventFullName' => 'Block']]],
        ])['proposals'][1]['e'];
        $this->assertSame('10:30', $solveWith(['09:40' => 0, '10:30' => 0], ['A' => ['Self', 'Block']]), 'no spare time at 09:40');
        $this->assertSame('10:10', $solveWith(['10:10' => 0, '10:40' => 0], ['A' => ['Self', 'Block']]), '30 and 60 spare minutes are both enough');
        $this->assertSame('09:40', $solveWith(['09:40' => 0, '10:30' => 0], ['A' => ['Self'], 'B' => ['Block']]), 'the block event is a teammate\'s');
        // Between self-scheduled events too: One has a single slot and is placed first
        $r = self::solve([
            'events' => ['e1' => self::event('One', 30, ['09:00' => 0]), 'e2' => self::event('Two', 30, ['09:30' => 0, '10:30' => 0])],
            'teams' => ['1' => self::team(['A' => ['One', 'Two']])],
        ]);
        $this->assertSame(['e1' => '09:00', 'e2' => '10:30'], $r['proposals'][1]);
    }

    public function testCutoffIsTheLatestStartTimeOfDay(): void
    {
        // Teams numbered up to 10 may start at 09:30 at the latest; the slots carry a day
        $r = self::solve([
            'events' => ['e' => self::event('Self', 20, ['Sat 09:30' => 1, 'Sat 10:00' => 0])],
            'teams' => ['5' => self::team(['A' => ['Self']]), '7' => self::team(['B' => ['Self']]), '20' => self::team(['C' => ['Self']])],
            'cutoffs' => [['maxTeamNumber' => 10, 'latestStartMin' => 570]],
        ]);
        $placed = array_filter([$r['proposals'][5]['e'], $r['proposals'][7]['e']]);
        $this->assertSame(['Sat 09:30'], array_values($placed), 'one of teams 5 and 7 takes the only slot they may start in');
        $this->assertArrayHasKey('e', $r['conflicts'][isset($r['conflicts'][5]) ? 5 : 7]);
        $this->assertSame('Sat 10:00', $r['proposals'][20]['e'], 'team 20 is above the cutoff');
    }

    public function testPairedTeamsOverlapInEitherOrderUnderTheDefaultRule(): void
    {
        // 20-minute event, a slot every 6 minutes, one team per slot: a pair may start at most 15 minutes apart
        $slots = [];
        for ($m = 540; $m < 660; $m += 6) {
            $slots[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = 1;
        }
        $teams = [];
        foreach (range(1, 8) as $n) {
            $teams[(string) $n] = self::team(["S$n" => ['Bridge']]);
        }
        $r = self::solve([
            'events' => ['b' => self::event('Bridge', 20, $slots)],
            'teams' => $teams,
            'pairs' => [['1', '8'], ['2', '7']],
            'pairEvents' => ['b'],
        ]);
        // The greedy pass left a team out here; the search places all eight
        $this->assertSame('solved', $r['status']);
        $this->assertTrue($r['stats']['optimal']);
        $min = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $pairs = 0;
        foreach ([[1, 8], [2, 7]] as [$a, $b]) {
            if ($r['proposals'][$a]['b'] === null || $r['proposals'][$b]['b'] === null) {
                continue;
            }
            $gap = abs($min($r['proposals'][$a]['b']) - $min($r['proposals'][$b]['b']));
            $this->assertLessThanOrEqual(15, $gap, "pair $a+$b starts $gap minutes apart");
            $pairs++;
        }
        $this->assertGreaterThan(0, $pairs, 'no pair was placed');
    }

    public function testTheTickedCombinationsDecideWhichOrderAndGapAPairMayHave(): void
    {
        // 20-minute event, slots at 09:00 and 10:00 (one team each): the only pair of times is apart, in either order
        $base = ['events' => ['e' => self::event('E', 20, ['09:00' => 1, '10:00' => 1])], 'teams' => ['1' => self::team(['A' => ['E']]), '2' => self::team(['B' => ['E']])],
            'pairs' => [['1', '2']], 'pairEvents' => ['e']];
        // No overlap, alternate after main (b): the main team takes 09:00, its alternate 10:00
        $r = self::solve($base + ['pairAllow' => ['overlapAfter' => false, 'apartAfter' => true, 'overlapBefore' => false]]);
        $this->assertSame(['1' => ['e' => '09:00'], '2' => ['e' => '10:00']], $r['proposals']);
        // Overlap only (the old rule): two slots an hour apart cannot both be used, one team is left out
        $r = self::solve($base + ['pairAllow' => PairRule::DEFAULT_ALLOW]);
        $this->assertCount(1, array_filter([$r['proposals'][1]['e'], $r['proposals'][2]['e']], fn ($t) => $t !== null));
        // Nothing ticked: no pair of times is allowed
        $r = self::solve($base + ['pairAllow' => ['overlapAfter' => false, 'apartAfter' => false, 'overlapBefore' => false]]);
        $this->assertCount(1, array_filter([$r['proposals'][1]['e'], $r['proposals'][2]['e']], fn ($t) => $t !== null));
        // The rule check names the combination that was made
        $in = $base + ['pairAllow' => ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true]];
        $this->assertSame(['pair 1+2: e at 09:00 and 10:00 break the pair rule (no overlap, alternate after main).'],
            ScheduleSolver::violations($in, ['1' => ['e' => '09:00'], '2' => ['e' => '10:00']]));
        $roomy = ['events' => ['e' => self::event('E', 20, ['09:00' => 2, '10:00' => 2])]] + $in;
        $this->assertSame([], ScheduleSolver::violations($roomy, ['1' => ['e' => '10:00'], '2' => ['e' => '10:00']]));
        $this->assertSame(['pair 1+2: e at 10:00 and 09:00 break the pair rule (no overlap, alternate before main).'],
            ScheduleSolver::violations($in, ['1' => ['e' => '10:00'], '2' => ['e' => '09:00']]));
    }

    public function testACellPlacedInAnAllowedConflictStillFollowsThePairRule(): void
    {
        // Team 1 (main) can only take E where it clashes with its own F, and E allows conflicts: the search leaves it for
        // the conflict pass. Team 2 (alternate) takes one of the two slots; the other is 10 minutes away, so the times
        // overlap, and only "no overlap, alternate after main" is ticked: the conflict pass must not place team 1 there.
        $e = self::event('E', 20, ['09:00' => 1, '09:10' => 1]);
        $e['allowConflicts'] = true;
        $input = ['events' => ['e' => $e, 'f' => self::event('F', 20, ['09:00' => 1])],
            'teams' => ['1' => self::team(['A' => ['E', 'F']]), '2' => self::team(['B' => ['E']])],
            'pairs' => [['1', '2']], 'pairEvents' => ['e'], 'pairAllow' => ['overlapAfter' => false, 'apartAfter' => true, 'overlapBefore' => false]];
        $r = self::solve($input);
        $this->assertNull($r['proposals'][1]['e'], 'team 1 was placed against the pair rule');
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
        // With overlap allowed it is placed, in the allowed conflict
        $r = self::solve(['pairAllow' => PairRule::DEFAULT_ALLOW] + $input);
        $this->assertNotNull($r['proposals'][1]['e']);
        $this->assertSame([], ScheduleSolver::violations(['pairAllow' => PairRule::DEFAULT_ALLOW] + $input, $r['proposals']));
    }

    public function testPairedTeamsGetTheClosestStartTimesTheRuleAllows(): void
    {
        // The alternate could take 12:00 (k order) or 09:30 (30 minutes after the main team, overlapping a quarter of the event)
        $r = self::solve(['events' => ['e' => self::event('E', 40, ['09:00' => 1, '12:00' => 1, '09:30' => 1])],
            'teams' => ['1' => self::team(['A' => ['E']]), '2' => self::team(['B' => ['E']])],
            'pairs' => [['1', '2']], 'pairEvents' => ['e'], 'pairAllow' => ['overlapAfter' => true, 'apartAfter' => true, 'overlapBefore' => false]]);
        $this->assertSame(['1' => ['e' => '09:00'], '2' => ['e' => '09:30']], $r['proposals']);
    }

    public function testCloserTimesInOtherEventsAreAPreferenceThatCanBeSwitchedOff(): void
    {
        // Event f (not paired): unlimited places, 12:00 listed first. A preference to be close puts the pair in one slot;
        // without it the less used slot wins and the two teams are apart
        $input = ['events' => ['e' => self::event('E', 20, ['09:00' => 1, '09:10' => 1]), 'f' => self::event('F', 20, ['12:00' => 0, '09:30' => 0])],
            'teams' => ['1' => self::team(['A1' => ['E'], 'A2' => ['F']]), '2' => self::team(['B1' => ['E'], 'B2' => ['F']])],   // other students: no spare-time preference between E and F
            'pairs' => [['1', '2']], 'pairEvents' => ['e'], 'pairAllow' => PairRule::DEFAULT_ALLOW];
        $r = self::solve($input);
        $this->assertSame($r['proposals'][1]['f'], $r['proposals'][2]['f'], 'closer times in the other events (the default)');
        $r = self::solve($input + ['closerElsewhere' => false]);
        $this->assertNotSame($r['proposals'][1]['f'], $r['proposals'][2]['f'], 'the preference is off');
    }

    public function testMultiPhaseEventsAreSeparateAndAnUnknownPairEventIsReported(): void
    {
        $r = self::solve([
            'events' => ['build' => self::event('Crash Car', 25, ['09:00' => 0]), 'test' => self::event('Crash Car', 20, ['10:00' => 1])],
            'teams' => ['1' => self::team(['A' => ['Crash Car']])],
            'pairs' => [['1', '2']],
            'pairEvents' => ['Nope'],
        ]);
        $this->assertSame(['build' => '09:00', 'test' => '10:00'], $r['proposals'][1]);
        $this->assertSame(['The paired event “Nope” is not on the schedule: untick it in the pair settings, or add its Schedule question.'], $r['pairingWarnings']);
    }

    public function testAnOptionalEventNeverTakesARequiredEventsTime(): void
    {
        // The student's required event fits only at 09:00, where the optional one also wants to be
        $r = self::solve([
            'events' => ['opt' => self::event('Optional', 30, ['09:00' => 0], false), 'req' => self::event('Required', 30, ['09:00' => 0])],
            'teams' => ['1' => self::team(['A' => ['Optional', 'Required']])],
        ]);
        $this->assertSame('09:00', $r['proposals'][1]['req']);
        $this->assertNull($r['proposals'][1]['opt']);
        $this->assertArrayHasKey('opt', $r['conflicts'][1]);
    }

    public function testSameInputSameProposal(): void
    {
        $input = $this->randomInstance(new \Random\Randomizer(new \Random\Engine\Mt19937(7)));
        $a = self::solve($input);
        $b = self::solve($input);
        unset($a['stats']['elapsedMs'], $b['stats']['elapsedMs']);
        $this->assertSame($a, $b);
    }

    /** Every proposal keeps capacity, student and block-event overlaps, cutoffs and pair overlap, on 300 random instances. */
    public function testEveryProposalKeepsTheRules(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(20261210));
        $checked = 0;
        for ($i = 0; $i < 300; $i++) {
            $input = $this->randomInstance($rng);
            $r = self::solve($input);
            $checked += $this->assertValid($input, $r, "instance $i");
        }
        $this->assertGreaterThan(1000, $checked, 'too few placements were checked');
    }

    private function randomInstance(\Random\Randomizer $rng): array
    {
        $names = ['A', 'B', 'C', 'D'];
        $events = [];
        foreach ($names as $i => $name) {
            $slots = [];
            foreach (range(0, $rng->getInt(1, 5)) as $k) {
                $m = 540 + 10 * $rng->getInt(0, 12);
                $slots[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = $rng->getInt(0, 2);
            }
            $events["e$i"] = self::event($name, $rng->getInt(1, 3) * 10, $slots, $rng->getInt(0, 4) > 0, 5 * $rng->getInt(0, 2));
        }
        $teams = [];
        $blocked = [];
        foreach (range(1, $rng->getInt(2, 6)) as $t) {
            $students = [];
            foreach (range(1, $rng->getInt(1, 3)) as $s) {
                $picked = array_values(array_filter($names, fn () => $rng->getInt(0, 2) === 0));
                $students["T{$t}S$s"] = $rng->getInt(0, 3) ? $picked : array_merge($picked, ['Block']);
            }
            $teams[(string) $t] = self::team($students);
            $start = 540 + 10 * $rng->getInt(0, 12);
            $blocked[(string) $t] = [['start' => $start, 'end' => $start + 20, 'passingTime' => 5 * $rng->getInt(0, 2), 'eventFullName' => 'Block']];
        }

        return [
            'events' => $events,
            'teams' => $teams,
            'blockedIntervalsByTeam' => $blocked,
            'cutoffs' => [['maxTeamNumber' => 2, 'latestStartMin' => 600]],
            'pairs' => [['3', '4']],
            'pairEvents' => ['e0'],
            'pairAllow' => ['overlapAfter' => true, 'apartAfter' => (bool) $rng->getInt(0, 1), 'overlapBefore' => (bool) $rng->getInt(0, 1)],
        ];
    }

    /** @return int placements checked */
    private function assertValid(array $in, array $r, string $ctx): int
    {
        $used = [];
        $busy = [];   // team => student => [[start, end, what]]
        $count = 0;
        foreach ($in['teams'] as $t => $team) {
            foreach ($in['blockedIntervalsByTeam'][$t] ?? [] as $b) {
                foreach ($team['students'] as $st) {
                    if (in_array($b['eventFullName'], $st['events'], true)) {
                        $busy[$t][$st['name']][] = [$b['start'], $b['end'], 'block', $b['passingTime'] ?? 0];
                    }
                }
            }
        }
        foreach ($r['proposals'] as $t => $byEvent) {
            foreach ($byEvent as $ek => $slot) {
                $ev = $in['events'][$ek];
                $takers = array_filter($in['teams'][$t]['students'], fn ($st) => in_array($ev['fullName'], $st['events'], true));
                if ($slot === null) {
                    $this->assertTrue(!$takers || isset($r['conflicts'][$t][$ek]), "$ctx: team $t $ek unplaced without a reason");
                    continue;
                }
                $this->assertNotEmpty($takers, "$ctx: team $t placed in $ek with no student registered");
                $ts = array_values(array_filter($ev['timeslots'], fn ($x) => $x['startTime'] === $slot))[0];
                $used[$ek][$slot] = ($used[$ek][$slot] ?? 0) + 1;
                if ($ts['capacity'] > 0) {
                    $this->assertLessThanOrEqual($ts['capacity'], $used[$ek][$slot], "$ctx: $ek $slot over capacity");
                }
                foreach ($in['cutoffs'] as $c) {
                    if ((int) $t <= $c['maxTeamNumber']) {
                        $this->assertLessThanOrEqual($c['latestStartMin'], $ts['startMin'] % 1440, "$ctx: team $t after its cutoff");
                    }
                }
                foreach ($takers as $st) {
                    foreach ($busy[$t][$st['name']] ?? [] as [$s, $e, $what, $pass]) {
                        $needed = max($pass, $ev['passingTime']);
                        $this->assertGreaterThanOrEqual($needed, max($s - $ts['endMin'], $ts['startMin'] - $e), "$ctx: {$st['name']} in $ek at $slot is too close to $what");
                    }
                    $busy[$t][$st['name']][] = [$ts['startMin'], $ts['endMin'], $ek, $ev['passingTime']];
                }
                $count++;
            }
        }
        foreach ($in['pairs'] as [$a, $b]) {
            foreach ($in['events'] as $ek => $ev) {
                $sa = $r['proposals'][$a][$ek] ?? null;
                $sb = $r['proposals'][$b][$ek] ?? null;
                if ($sa === null || $sb === null || !in_array($ek, $in['pairEvents'], true)) {
                    continue;
                }
                $slot = fn ($s) => array_values(array_filter($ev['timeslots'], fn ($x) => $x['startTime'] === $s))[0];
                [$ma, $mb] = [$slot($sa), $slot($sb)];
                $this->assertTrue(PairRule::allowed($ma['startMin'], $ma['endMin'], $mb['startMin'], $mb['endMin'], $ev['length'], $in['pairAllow']), "$ctx: pair $a+$b in $ek breaks the pair rule");
            }
        }

        return $count;
    }

    public function testAnEventWhoseSlotsAreAllTakenSaysSo(): void
    {
        $ev = self::event('Oral', 15, []) + ['allSlotsFull' => true];
        $r = self::solve(['events' => ['oa' => $ev], 'teams' => ['1' => self::team(['A' => ['Oral']])]]);
        $this->assertSame('Every timeslot is already taken by entries the solver does not schedule.', $r['conflicts'][1]['oa']);
    }

    public function testATimedOutSolveIsReportedAndCannotBeApplied(): void
    {
        $r = (new ScheduleSolver(0.0))->solve([
            'events' => ['oa' => self::event('Oral', 15, ['09:00' => 0])],
            'teams' => ['1' => self::team(['A' => ['Oral']])],
        ]);
        $this->assertTrue($r['stats']['timedOut']);
        $this->assertNull($r['proposals'][1]['oa']);
        $this->assertSame(['The solver ran out of time, so this proposal is incomplete. Open the page again; if it keeps happening, the schedule is too large for the solver.'],
            SchedulesolverModel::blockers([], $r));
        $this->assertSame(['x'], SchedulesolverModel::blockers(['x'], ['stats' => ['timedOut' => false]]));
    }

    /**
     * The search against an exhaustive one: on small random instances (up to 9 cells, capacity 1, pairs) the solver
     * proves its result optimal and places as many cells as the best assignment there is, required first.
     */
    public function testTheSearchFindsTheBestScheduleOnSmallInstances(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(42));
        $compared = $short = 0;
        for ($n = 0; $n < 400; $n++) {
            $events = [];
            foreach (['A', 'B', 'C'] as $k => $name) {
                $slots = [];
                foreach (range(0, $rng->getInt(0, 2)) as $_) {
                    $m = 540 + 10 * $rng->getInt(0, 6);
                    $slots[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = 1;
                }
                $events["e$k"] = self::event($name, 20, $slots, $k < 2, 10 * $rng->getInt(0, 1));
            }
            $teams = [];
            foreach (range(1, $rng->getInt(2, 4)) as $t) {
                $teams[(string) $t] = self::team(["S$t" => array_values(array_filter(['A', 'B', 'C'], fn () => $rng->getInt(0, 1) === 1))]);
            }
            $input = ['events' => $events, 'teams' => $teams, 'pairs' => $rng->getInt(0, 1) ? [['1', '2']] : [], 'pairEvents' => ['e0'],
                'pairAllow' => ['overlapAfter' => (bool) $rng->getInt(0, 1), 'apartAfter' => (bool) $rng->getInt(0, 1), 'overlapBefore' => (bool) $rng->getInt(0, 1)]];
            $cells = [];
            foreach ($teams as $t => $team) {
                foreach ($events as $ek => $ev) {
                    if (in_array($ev['fullName'], $team['students'][0]['events'], true)) $cells[] = [(string) $t, $ek];
                }
            }
            if (count($cells) > 9) continue;
            $best = $this->exhaustive($input, $cells);
            $r = (new ScheduleSolver(5.0))->solve($input);
            $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']), "instance $n");
            $this->assertTrue($r['stats']['optimal'], "instance $n: not proven");
            $this->assertSame($best, self::unplaced($input, $r['proposals']), "instance $n: " . json_encode($input));
            $compared++;
            $short += $best[0] + $best[1] > 0 ? 1 : 0;
        }
        $this->assertGreaterThan(250, $compared, 'too few instances compared');
        $this->assertGreaterThan(30, $short, 'too few instances where something cannot be placed');
    }

    /** [required unplaced, optional unplaced] of a proposal. */
    private static function unplaced(array $input, array $proposals): array
    {
        $out = [0, 0];
        foreach ($input['teams'] as $t => $team) {
            foreach ($input['events'] as $ek => $ev) {
                if (($team['scope'] ?? null) !== ($ev['scope'] ?? null)) continue;   // another division's event
                $takes = false;
                foreach ($team['students'] as $st) $takes = $takes || in_array($ev['fullName'], $st['events'], true);
                if ($takes && ($proposals[$t][$ek] ?? null) === null) $out[$ev['required'] ? 0 : 1]++;
            }
        }
        return $out;
    }

    /**
     * The rules, written apart from ScheduleSolver::violations() so the optimality test does not check the solver
     * against itself: capacity (a pool's events count together), a student's events at least the larger passing time
     * apart, the pair rule (a scope's own settings).
     */
    private static function keepsRules(array $input, array $proposals): bool
    {
        $placed = [];   // [team, event key, start, end, passing]
        $used = [];
        foreach ($proposals as $t => $byEvent) {
            foreach ($byEvent as $ek => $start) {
                if ($start === null) continue;
                $ev = $input['events'][$ek];
                $ts = array_values(array_filter($ev['timeslots'], fn ($x) => $x['startTime'] === $start))[0];
                $pool = isset($input['pools'][$ek]) ? 'p' . $input['pools'][$ek] : 'e' . $ek;
                $used[$pool][$start] = ($used[$pool][$start] ?? 0) + 1;
                if ($ts['capacity'] > 0 && $used[$pool][$start] > $ts['capacity']) return false;
                $placed[] = [(string) $t, $ek, $ts['startMin'], $ts['endMin'], $ev['passingTime'], $ev['fullName']];
            }
        }
        foreach ($placed as $x => [$t1, $e1, $s1, $f1, $p1, $n1]) {
            foreach (array_slice($placed, $x + 1) as [$t2, $e2, $s2, $f2, $p2, $n2]) {
                if ($t1 !== $t2) continue;
                foreach ($input['teams'][$t1]['students'] as $st) {
                    $both = in_array($n1, $st['events'], true) && in_array($n2, $st['events'], true);
                    if ($both && ($s2 >= $f1 ? $s2 - $f1 : $s1 - $f2) < max($p1, $p2)) return false;
                }
            }
        }
        foreach ($input['pairs'] ?? [] as [$a, $b]) {
            foreach ($input['events'] as $ek => $ev) {
                if (!in_array($ek, $input['pairEvents'] ?? [], true)) continue;
                $sa = $proposals[$a][$ek] ?? null;
                $sb = $proposals[$b][$ek] ?? null;
                if ($sa === null || $sb === null) continue;
                $slot = fn ($s) => array_values(array_filter($ev['timeslots'], fn ($x) => $x['startTime'] === $s))[0];
                [$ma, $mb] = [$slot($sa), $slot($sb)];
                $settings = isset($ev['scope']) ? ($input['scopes'][$ev['scope']] ?? []) : $input;
                if (!PairRule::allowed($ma['startMin'], $ma['endMin'], $mb['startMin'], $mb['endMin'], $ev['length'], PairRule::allow($settings['pairAllow'] ?? null))) return false;
            }
        }
        return true;
    }

    /** The lexicographically best [required, optional] unplaced over every assignment the rule check accepts. */
    private function exhaustive(array $input, array $cells): array
    {
        $best = [PHP_INT_MAX, PHP_INT_MAX];
        $proposals = [];
        foreach ($input['teams'] as $t => $_) {
            foreach ($input['events'] as $ek => $_e) $proposals[(string) $t][$ek] = null;
        }
        $rec = function (int $idx) use (&$rec, &$best, &$proposals, $cells, $input): void {
            if (!self::keepsRules($input, $proposals)) return;   // prune: rules only get worse
            if ($idx === count($cells)) {
                $u = self::unplaced($input, $proposals);
                if ($u < $best) $best = $u;
                return;
            }
            [$t, $ek] = $cells[$idx];
            foreach (array_merge([null], array_column($input['events'][$ek]['timeslots'], 'startTime')) as $start) {
                $proposals[$t][$ek] = $start;
                $rec($idx + 1);
            }
            $proposals[$t][$ek] = null;
        };
        $rec(0);
        return $best;
    }

    // ── shared timeslots (plan Phase 13c): pools and scopes ──

    /** Two divisions' Boomilever in one pool: one place at 09:00 for both, and each team needs only its own division's event. */
    public function testAPoolsEventsShareEachStartTimesPlaces(): void
    {
        $boom = fn (string $scope) => self::event('Boomilever', 20, ['09:00' => 1, '09:30' => 1]) + ['scope' => $scope];
        $input = [
            'events' => ['b' => $boom('B'), 'c' => $boom('C')],
            'teams' => [
                'B:1' => self::team(['Ann' => ['Boomilever']]) + ['scope' => 'B', 'number' => '1'],
                'C:1' => self::team(['Cat' => ['Boomilever']]) + ['scope' => 'C', 'number' => '1'],
                'C:2' => self::team(['Dan' => ['Boomilever']]) + ['scope' => 'C', 'number' => '2'],
            ],
            'pools' => ['b' => 'boom', 'c' => 'boom'],
        ];
        $r = self::solve($input);
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
        // B's team is never placed in C's event, nor C's teams in B's
        $this->assertNull($r['proposals']['B:1']['c']);
        $this->assertNull($r['proposals']['C:1']['b']);
        $this->assertSame(ScheduleSolver::NO_STUDENT, ScheduleSolver::need($input['teams']['B:1'], 'c', $input['events']['c']));
        // Three teams for two places together: one is not placed, and says why
        $placed = array_filter([$r['proposals']['B:1']['b'], $r['proposals']['C:1']['c'], $r['proposals']['C:2']['c']]);
        $this->assertCount(2, $placed);
        $this->assertCount(2, array_unique($placed));
        $this->assertSame(1, $r['stats']['cellsInfeasible']);
        $this->assertTrue($r['stats']['optimal']);
        // Without the pool each event has its own places: all three fit
        unset($input['pools']);
        $this->assertSame(0, self::solve($input)['stats']['cellsInfeasible']);

        // The bound matches a pool's cells against its places together: two divisions' teams that can only take
        // 09:00 (a block event at 09:30) cannot both have it, though the pool has a place for each cell
        $boom3 = fn (string $scope) => self::event('Boomilever', 20, ['09:00' => 1, '10:30' => 1, '11:00' => 1]) + ['scope' => $scope];
        $block = [['start' => 570, 'end' => 720, 'passingTime' => 0, 'eventFullName' => 'Lunch']];
        $r = self::solve([
            'events' => ['b' => $boom3('B'), 'c' => $boom3('C')],
            'teams' => [
                'B:1' => self::team(['Ann' => ['Boomilever', 'Lunch']]) + ['scope' => 'B'],
                'C:1' => self::team(['Cat' => ['Boomilever', 'Lunch']]) + ['scope' => 'C'],
                'C:2' => self::team(['Dan' => ['Boomilever']]) + ['scope' => 'C'],
            ],
            'blockedIntervalsByTeam' => ['B:1' => $block, 'C:1' => $block],
            'pools' => ['b' => 'boom', 'c' => 'boom'],
        ]);
        $this->assertSame(1, $r['stats']['cellsInfeasible']);
        $this->assertSame(1, $r['stats']['unplacedLowerBound'], 'the root bound proves it');
    }

    /** The rule check counts a pool's places together, and a pin in one event takes the place in the other. */
    public function testThePoolIsInTheRuleCheckAndPinsTakeItsPlaces(): void
    {
        $boom = fn (string $scope) => self::event('Boomilever', 20, ['09:00' => 1, '09:30' => 1]) + ['scope' => $scope];
        $input = [
            'events' => ['b' => $boom('B'), 'c' => $boom('C')],
            'teams' => ['B:1' => self::team(['Ann' => ['Boomilever']]) + ['scope' => 'B'], 'C:1' => self::team(['Cat' => ['Boomilever']]) + ['scope' => 'C']],
            'pools' => ['b' => 'boom', 'c' => 'boom'],
        ];
        $this->assertSame(['b 09:00 is over capacity.'], ScheduleSolver::violations($input, ['B:1' => ['b' => '09:00', 'c' => null], 'C:1' => ['b' => null, 'c' => '09:00']]));
        $r = self::solve($input + ['pins' => ['B:1' => ['b' => '09:00']]]);
        $this->assertSame(['09:00', '09:30'], [$r['proposals']['B:1']['b'], $r['proposals']['C:1']['c']]);
    }

    /** A cutoff and the pair settings of a scope apply to its own teams and events; a team's number is its 'number'. */
    public function testAScopesCutoffAndPairSettingsStayInIt(): void
    {
        $ev = fn (string $scope) => self::event('Oral', 20, ['09:00' => 2, '11:00' => 2]) + ['scope' => $scope];
        $input = [
            'events' => ['b' => $ev('B'), 'c' => $ev('C')],
            'teams' => [
                'B:1' => self::team(['Ann' => ['Oral']]) + ['scope' => 'B', 'number' => '1'],
                'B:2' => self::team(['Bob' => ['Oral']]) + ['scope' => 'B', 'number' => '2'],
                'C:1' => self::team(['Cat' => ['Oral']]) + ['scope' => 'C', 'number' => '1'],
                'C:2' => self::team(['Dan' => ['Oral']]) + ['scope' => 'C', 'number' => '2'],
            ],
            // Teams up to 1 start by 10:00, in C only
            'cutoffs' => [['maxTeamNumber' => 1, 'latestStartMin' => 600, 'scope' => 'C']],
            // Pairs: B's must overlap, C's must be apart
            'pairs' => [['B:1', 'B:2'], ['C:1', 'C:2']],
            'pairEvents' => ['b', 'c'],
            'scopes' => [
                'B' => ['pairAllow' => ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true]],
                'C' => ['pairAllow' => ['overlapAfter' => false, 'apartAfter' => true, 'overlapBefore' => false]],
            ],
            'pins' => ['B:1' => ['b' => '11:00']],
        ];
        $r = self::solve($input);
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
        $this->assertSame('11:00', $r['proposals']['B:2']['b'], 'B: overlap with the pinned main team');
        $this->assertSame(['09:00', '11:00'], [$r['proposals']['C:1']['c'], $r['proposals']['C:2']['c']], 'C: cutoff for team 1, apart after');
        // The rule check reads the same: C's cutoff names team 1 of C only, B's pair rule is B's
        $this->assertSame(['team C:1: c at 11:00 is after its cutoff.'], array_values(array_filter(
            ScheduleSolver::violations($input, ['C:1' => ['c' => '11:00']] + $r['proposals']), fn ($v) => str_contains($v, 'cutoff'))));
        $this->assertSame([], ScheduleSolver::violations($input, ['B:1' => ['b' => '11:00'], 'B:2' => ['b' => '11:00']] + $r['proposals']));

        // The cutoff in the search: C's team 1 cannot start at 11:00, B's team 1 can
        $late = fn (string $scope) => self::event('Written', 20, ['11:00' => 2]) + ['scope' => $scope];
        $r = self::solve(['events' => ['wb' => $late('B'), 'wc' => $late('C')], 'cutoffs' => $input['cutoffs'], 'teams' => [
            'B:1' => self::team(['Ann' => ['Written']]) + ['scope' => 'B', 'number' => '1'],
            'C:1' => self::team(['Cat' => ['Written']]) + ['scope' => 'C', 'number' => '1'],
        ]]);
        $this->assertSame('11:00', $r['proposals']['B:1']['wb']);
        $this->assertNull($r['proposals']['C:1']['wc']);
        $this->assertSame('Team-number cutoff removed all late slots.', $r['conflicts']['C:1']['wc']);
    }

    /**
     * Joint runs against an exhaustive search: two divisions (scopes), a pooled event, per-scope pairs and settings; on
     * small random instances (up to 9 cells) the solver proves its result optimal and places as many as the best there is.
     */
    public function testTheSearchFindsTheBestJointScheduleOnSmallInstances(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(1329));
        $compared = $short = $pooledShort = 0;
        for ($n = 0; $n < 400; $n++) {
            $events = [];
            $pools = [];
            $starts = [];
            foreach (range(0, $rng->getInt(1, 3)) as $_) {
                $m = 540 + 10 * $rng->getInt(0, 6);
                $starts[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = $rng->getInt(1, 2);
            }
            foreach (['B', 'C'] as $scope) {
                // A pooled event (same timeslots in both, as the field editor keeps them) and one of the scope's own
                $events["s$scope"] = self::event('Shared', 20, $starts, $rng->getInt(0, 2) > 0, 10 * $rng->getInt(0, 1)) + ['scope' => $scope];
                $pools["s$scope"] = 'shared';
                $own = [];
                foreach (range(0, $rng->getInt(0, 1)) as $_) {
                    $m = 540 + 10 * $rng->getInt(0, 6);
                    $own[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = 1;
                }
                $events["o$scope"] = self::event('Own', 20, $own, (bool) $rng->getInt(0, 1)) + ['scope' => $scope];
            }
            $teams = [];
            $cells = [];
            foreach (['B', 'C'] as $scope) {
                foreach (range(1, $rng->getInt(1, 3)) as $t) {
                    $picked = array_values(array_filter(['Shared', 'Own'], fn () => $rng->getInt(0, 2) > 0));
                    $teams["$scope:$t"] = self::team(["S$scope$t" => $picked]) + ['scope' => $scope, 'number' => (string) $t];
                    foreach (['s', 'o'] as $p) {
                        if (in_array($events["$p$scope"]['fullName'], $picked, true)) $cells[] = ["$scope:$t", "$p$scope"];
                    }
                }
            }
            $scopes = [];
            foreach (['B', 'C'] as $scope) {
                $scopes[$scope] = ['pairAllow' => ['overlapAfter' => (bool) $rng->getInt(0, 1), 'apartAfter' => (bool) $rng->getInt(0, 1), 'overlapBefore' => (bool) $rng->getInt(0, 1)]];
            }
            $pairs = [];
            foreach (['B', 'C'] as $scope) {
                if (isset($teams["$scope:2"]) && $rng->getInt(0, 1)) $pairs[] = ["$scope:1", "$scope:2"];
            }
            $input = ['events' => $events, 'teams' => $teams, 'pools' => $pools, 'scopes' => $scopes, 'pairs' => $pairs, 'pairEvents' => ['sB', 'sC']];
            if (count($cells) > 9) continue;
            $best = $this->exhaustive($input, $cells);
            $r = (new ScheduleSolver(5.0))->solve($input);
            $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']), "instance $n");
            $this->assertTrue(self::keepsRules($input, $r['proposals']), "instance $n: the independent check");
            $this->assertTrue($r['stats']['optimal'], "instance $n: not proven");
            $this->assertSame($best, self::unplaced($input, $r['proposals']), "instance $n: " . json_encode($input));
            $compared++;
            $short += $best[0] + $best[1] > 0 ? 1 : 0;
            // Instances the pool decides: apart, each division's teams would all fit
            $apart = $input;
            unset($apart['pools']);
            $pooledShort += $best !== $this->exhaustive($apart, $cells) ? 1 : 0;
        }
        $this->assertGreaterThan(250, $compared, 'too few instances compared');
        $this->assertGreaterThan(30, $short, 'too few instances where something cannot be placed');
        $this->assertGreaterThan(15, $pooledShort, 'too few instances where the shared places decide');
    }

    /**
     * With no search budget the result is the greedy pass plus the repair. On random mid-size instances the repair
     * fires on some (seen: 4 of 200), its schedules keep the rules, it only adds placements, and the full search
     * never places fewer.
     */
    // ── Timeslot Use: Cluster (Phase 13c step 3) ──────────────────────────

    /** Cluster: as few timeslots as possible, side by side, the earlier at an equal span; Spread (default) uses them all. */
    public function testClusterUsesTheFewestTimeslotsSideBySide(): void
    {
        $teams = [];
        foreach (range(1, 4) as $t) {
            $teams[(string) $t] = self::team(["S$t" => ['Boomilever']]);
        }
        $input = ['events' => ['b' => self::event('Boomilever', 20, ['09:00' => 2, '09:30' => 2, '10:00' => 2, '10:30' => 2])], 'teams' => $teams];
        $spread = self::solve($input);
        $this->assertCount(4, array_unique(array_column($spread['proposals'], 'b')), 'spread: one team per timeslot');
        $this->assertSame([], $spread['spans']);

        $input['events']['b']['timePreference'] = 'cluster';
        $r = self::solve($input);
        $this->assertSame(0, $r['stats']['cellsInfeasible']);
        $this->assertSame(['09:00' => 2, '09:30' => 2], array_count_values(array_column($r['proposals'], 'b')));
        $this->assertSame(['b' => ['used' => 2, 'of' => 4, 'first' => '09:00', 'last' => '09:30']], $r['spans']);
    }

    /** Total minutes from the first used start to the last used end, per event (its pool), with what pins and other entries take. */
    private static function spanMinutes(array $input, array $proposals): int
    {
        $lo = $hi = [];
        $add = function (string $ek, string $start) use ($input, &$lo, &$hi): void {
            $g = $input['pools'][$ek] ?? $ek;
            foreach ($input['events'][$ek]['timeslots'] as $ts) {
                if ($ts['startTime'] === $start) {
                    $lo[$g] = min($lo[$g] ?? PHP_INT_MAX, $ts['startMin']);
                    $hi[$g] = max($hi[$g] ?? PHP_INT_MIN, $ts['endMin']);
                }
            }
        };
        foreach ($proposals as $byEvent) {
            foreach ($byEvent as $ek => $start) {
                if ($start !== null) $add((string) $ek, $start);
            }
        }
        foreach ($input['events'] as $ek => $ev) {
            foreach ($ev['timeslots'] as $ts) {
                if (!empty($ts['taken'])) $add((string) $ek, $ts['startTime']);
            }
        }
        return array_sum(array_map(fn ($g) => $hi[$g] - $lo[$g], array_keys($lo)));
    }

    /**
     * Cluster is a preference: it never places fewer events than Spread and every proposal keeps the rules. Its spans
     * are much shorter in all, though not always (a team's events in two Cluster events can lock each other: about 1
     * instance in 100 is longer than Spread's; measured, not optimised, plan Phase 13c C12).
     */
    public function testClusterNeverPlacesFewerAndKeepsTheRules(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(20261229));
        $shorter = $longer = $spreadTotal = $clusterTotal = 0;
        for ($i = 0; $i < 200; $i++) {
            $input = $this->randomInstance($rng);
            $spread = self::solve($input);
            foreach ($input['events'] as &$ev) {
                $ev['timePreference'] = 'cluster';
            }
            unset($ev);
            $r = self::solve($input);
            $this->assertValid($input, $r, "instance $i");
            $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']), "instance $i");
            $this->assertSame(self::unplaced($input, $spread['proposals']), self::unplaced($input, $r['proposals']), "instance $i: as many placed");
            [$a, $b] = [self::spanMinutes($input, $spread['proposals']), self::spanMinutes($input, $r['proposals'])];
            $spreadTotal += $a;
            $clusterTotal += $b;
            $shorter += $b < $a ? 1 : 0;
            $longer += $b > $a ? 1 : 0;
        }
        $this->assertGreaterThan(120, $shorter, 'Cluster shortens most spans');
        $this->assertLessThanOrEqual(3, $longer, 'rarely longer');
        $this->assertLessThan(0.8 * $spreadTotal, $clusterTotal, 'much shorter in all');
    }

    /** One event whose teams all fit: Cluster's span is the shortest any schedule placing them all has (exhaustive search). */
    public function testClusterFindsTheShortestSpanForOneEvent(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(1229));
        $checked = 0;
        for ($i = 0; $i < 300 && $checked < 60; $i++) {
            $slots = [];
            foreach (range(0, $rng->getInt(2, 6)) as $_) {
                $m = 540 + 10 * $rng->getInt(0, 15);
                $slots[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = $rng->getInt(1, 2);
            }
            ksort($slots);
            $teams = $blocked = [];
            foreach (range(1, $rng->getInt(2, 5)) as $t) {
                $teams[(string) $t] = self::team(["S$t" => ['Boomilever', 'Block']]);
                $b = 540 + 10 * $rng->getInt(0, 15);
                $blocked[(string) $t] = [['start' => $b, 'end' => $b + 20, 'passingTime' => 0, 'eventFullName' => 'Block']];
            }
            $input = ['events' => ['b' => self::event('Boomilever', 20, $slots) + ['timePreference' => 'cluster']], 'teams' => $teams, 'blockedIntervalsByTeam' => $blocked];
            $r = self::solve($input);
            if ($r['stats']['cellsInfeasible'] > 0) continue;
            // Every schedule placing all teams: the shortest span
            $ts = $input['events']['b']['timeslots'];
            $best = PHP_INT_MAX;
            $rec = function (array $left, array $at) use (&$rec, &$best, $ts, $input): void {
                if (!$left) {
                    $lo = min(array_map(fn ($k) => $ts[$k]['startMin'], $at));
                    $hi = max(array_map(fn ($k) => $ts[$k]['endMin'], $at));
                    $best = min($best, $hi - $lo);
                    return;
                }
                $t = array_shift($left);
                $b = $input['blockedIntervalsByTeam'][$t][0];
                foreach ($ts as $k => $slot) {
                    if (count(array_keys($at, $k, true)) >= $slot['capacity'] || ($slot['startMin'] < $b['end'] && $b['start'] < $slot['endMin'])) continue;
                    $rec($left, $at + [$t => $k]);
                }
            };
            $rec(array_map('strval', array_keys($teams)), []);
            $this->assertSame($best, self::spanMinutes($input, $r['proposals']), "instance $i");
            $checked++;
        }
        $this->assertGreaterThanOrEqual(60, $checked);
    }

    /** The span counts what pins and other entries take; a pool's divisions are clustered together. */
    public function testAClusterSpanCountsPinsOtherEntriesAndThePool(): void
    {
        $slots = ['09:00' => 1, '09:30' => 1, '10:00' => 1, '10:30' => 1, '11:00' => 1];
        $teams = ['1' => self::team(['Ann' => ['Boomilever']]), '2' => self::team(['Ben' => ['Boomilever']])];
        $ev = self::event('Boomilever', 20, $slots) + ['timePreference' => 'cluster'];
        // A pin at 11:00: the others go next to it
        $r = self::solve(['events' => ['b' => $ev], 'teams' => $teams + ['3' => self::team(['Cat' => ['Boomilever']])], 'pins' => ['3' => ['b' => '11:00']]]);
        $this->assertEqualsCanonicalizing(['10:00', '10:30'], [$r['proposals']['1']['b'], $r['proposals']['2']['b']]);
        $this->assertSame(['used' => 3, 'of' => 5, 'first' => '10:00', 'last' => '11:00'], $r['spans']['b']);
        // Another entry's pick at 10:00 (full there): the teams go on either side of it
        $taken = $ev;
        $taken['timeslots'][2] += ['full' => true, 'taken' => 1];
        $r = self::solve(['events' => ['b' => $taken], 'teams' => $teams]);
        $this->assertEqualsCanonicalizing(['09:00', '09:30'], [$r['proposals']['1']['b'], $r['proposals']['2']['b']], 'the span 09:00–10:20 with it, as short as 09:30–10:50 and earlier');
        // A pool: the two divisions' teams take the first timeslots together
        $boom = fn (string $scope) => self::event('Boomilever', 20, ['09:00' => 2, '09:30' => 2, '10:00' => 2]) + ['scope' => $scope, 'timePreference' => 'cluster'];
        $input = [
            'events' => ['b' => $boom('B'), 'c' => $boom('C')],
            'teams' => ['B:1' => self::team(['Ann' => ['Boomilever']]) + ['scope' => 'B'], 'C:1' => self::team(['Cat' => ['Boomilever']]) + ['scope' => 'C'],
                'C:2' => self::team(['Dan' => ['Boomilever']]) + ['scope' => 'C']],
            'pools' => ['b' => 'boom', 'c' => 'boom'],
        ];
        $r = self::solve($input);
        $this->assertSame(0, $r['stats']['cellsInfeasible']);
        $this->assertSame(['09:00' => 2, '09:30' => 1], array_count_values(array_filter([$r['proposals']['B:1']['b'], $r['proposals']['C:1']['c'], $r['proposals']['C:2']['c']])));
        $this->assertSame($r['spans']['b'], $r['spans']['c']);
        $this->assertSame(['used' => 2, 'of' => 3, 'first' => '09:00', 'last' => '09:30'], $r['spans']['b']);
    }

    /**
     * A free timeslot inside the span that would leave the supervisor idle takes a team from a timeslot that keeps a team,
     * pin or other entry: an end one (here the pins hold both ends), else one inside.
     */
    public function testClusterFillsAGapFromATimeslotThatKeepsOthers(): void
    {
        $slots = ['09:00' => 2, '09:20' => 2, '09:40' => 2, '10:00' => 2];
        $block = fn (int $start) => [['start' => $start, 'end' => $start + 20, 'passingTime' => 0, 'eventFullName' => 'Block']];
        $team = fn (string $name) => self::team([$name => ['Boomilever', 'Block']]);
        // Pins at 09:00 and 09:40; Cat prefers 09:40 (spare time after her block), Dan 09:00: 09:20 stays free in between
        $input = ['events' => ['b' => self::event('Boomilever', 20, array_slice($slots, 0, 3, true)) + ['timePreference' => 'cluster']],
            'teams' => ['P1' => self::team(['Pia' => ['Boomilever']]), 'P2' => self::team(['Pat' => ['Boomilever']]), 'C' => $team('Cat'), 'D' => $team('Dan')],
            'blockedIntervalsByTeam' => ['C' => $block(520), 'D' => $block(600)],
            'pins' => ['P1' => ['b' => '09:00'], 'P2' => ['b' => '09:40']]];
        $r = self::solve($input);
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
        $this->assertContains('09:20', [$r['proposals']['C']['b'], $r['proposals']['D']['b']], 'the gap is filled: ' . json_encode($r['proposals']));
        $this->assertSame(3, $r['spans']['b']['used']);
        // Pins at both ends (09:00, 10:00); Cat and Dan both prefer 09:40: one of them moves to 09:20
        $input['events']['b'] = self::event('Boomilever', 20, $slots) + ['timePreference' => 'cluster'];
        $input['blockedIntervalsByTeam'] = ['C' => $block(520), 'D' => $block(520)];
        $input['pins'] = ['P1' => ['b' => '09:00'], 'P2' => ['b' => '10:00']];
        $r = self::solve($input);
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
        $this->assertEqualsCanonicalizing(['09:20', '09:40'], [$r['proposals']['C']['b'], $r['proposals']['D']['b']], 'from a timeslot inside: ' . json_encode($r['proposals']));
    }

    /** Timeslots that share a start time (unlimited places): Cluster ends, within the safety stop, keeping the rules. */
    public function testClusterEndsOnTimeslotsThatShareATimeAndKeepsTheSafetyStop(): void
    {
        $input = self::wideWindowTournament();
        foreach ($input['events'] as &$ev) {
            $ev['timePreference'] = 'cluster';
        }
        unset($ev);
        $start = microtime(true);
        $r = (new ScheduleSolver(2.0))->solve($input);
        $this->assertLessThan(8.0, microtime(true) - $start, 'the solve overran its safety stop and the few seconds after it');
        $this->assertSame(80, $r['stats']['cellsAssigned']);
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
        // An 84-team tournament shaped like the real one: the same placements as Spread, well within the stop
        $input = self::realisticTournament(7);
        $spread = (new ScheduleSolver())->solve($input);
        foreach ($input['events'] as &$ev) {
            $ev['timePreference'] = 'cluster';
        }
        unset($ev);
        $r = (new ScheduleSolver())->solve($input);
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
        $this->assertSame($spread['stats']['cellsAssigned'], $r['stats']['cellsAssigned']);
        $this->assertLessThan(self::spanMinutes($input, $spread['proposals']), self::spanMinutes($input, $r['proposals']));
    }

    public function testTheRepairPassOnlyAddsPlacements(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(5));
        $fired = 0;
        for ($n = 0; $n < 200; $n++) {
            $events = [];
            foreach (['A', 'B', 'C', 'D'] as $k => $name) {
                $len = 10 * $rng->getInt(1, 3);
                $slots = [];
                foreach (range(0, $rng->getInt(1, 5)) as $_) {
                    $m = 540 + 10 * $rng->getInt(0, 12);
                    $slots[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = $rng->getInt(1, 2);
                }
                $events["e$k"] = self::event($name, $len, $slots);
            }
            $teams = [];
            foreach (range(1, $rng->getInt(3, 8)) as $t) {
                $students = [];
                foreach (range(1, $rng->getInt(1, 3)) as $s) {
                    $students["S$s"] = array_values(array_filter(['A', 'B', 'C', 'D'], fn () => $rng->getInt(0, 1) === 1));
                }
                $teams[(string) $t] = self::team($students);
            }
            $input = ['events' => $events, 'teams' => $teams];
            $repaired = (new ScheduleSolver(5.0, 0))->solve($input);
            $this->assertSame([], ScheduleSolver::violations($input, $repaired['proposals']), "instance $n");
            $full = (new ScheduleSolver(5.0))->solve($input);
            $this->assertGreaterThanOrEqual($repaired['stats']['cellsAssigned'], $full['stats']['cellsAssigned'], "instance $n");
            if ($repaired['stats']['repaired'] > 0) {
                $fired++;
                $this->assertFalse($repaired['stats']['optimal']);
                $this->assertTrue($repaired['stats']['searchStopped']);
            }
        }
        $this->assertGreaterThan(0, $fired, 'the repair never fired: the test shows nothing');
    }

    /**
     * A slow server: the safety clock ends the search after the first complete schedule. That is not a timeout; the
     * best schedule so far is returned (valid, not proven). Only a stop before any complete schedule is a timeout.
     * The instance has the shape of a real definition (8 events, 84 teams of 12 students, 10 block events) and
     * takes about 6 s to prove on the dev box, so a 0.5 s clock always stops it first.
     */
    public function testAClockStopAfterTheFirstScheduleReturnsTheBestSoFar(): void
    {
        $input = self::realisticTournament(1);
        $r = (new ScheduleSolver(0.5, PHP_INT_MAX))->solve($input);
        $this->assertFalse($r['stats']['timedOut']);
        $this->assertTrue($r['stats']['searchStopped']);
        $this->assertFalse($r['stats']['optimal']);
        $this->assertGreaterThan(550, $r['stats']['cellsAssigned']);
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
        $this->assertSame([], SchedulesolverModel::blockers([], $r), 'a stopped search can be applied');
    }

    /**
     * The root bounds stop with the safety clock (independent review): every team has one student in 8 events of 30 min
     * whose 40 slots all start in a 42-minute window, so most of a team's events can never fit and the per-team bound
     * runs long. Before, the bounds ignored the clock (about 29 s, then "ran out of time" with no proposal, or a PHP
     * time-limit fatal); now they stop at a share of it and the search returns a schedule.
     */
    public function testTheRootBoundsStopWithTheSafetyClock(): void
    {
        $input = self::wideWindowTournament();
        $start = microtime(true);
        $r = (new ScheduleSolver(2.0))->solve($input);
        $this->assertLessThan(4.0, microtime(true) - $start, 'the solve overran its 2 s safety stop');
        $this->assertFalse($r['stats']['timedOut']);
        $this->assertSame(80, $r['stats']['cellsAssigned'], 'two 30-minute events fit in each student\'s window');
        $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']));
    }

    /**
     * A safety stop that lands inside the per-team bound's search, whatever the machine's speed (CI found
     * the stop marker overflowing the call counter to a float: TypeError on the next call).
     */
    public function testASafetyStopInsideTheTeamBoundIsHandled(): void
    {
        $input = self::wideWindowTournament();
        foreach ([0.02, 0.05, 0.1, 0.2, 0.5] as $clock) {
            $r = (new ScheduleSolver($clock))->solve($input);
            $this->assertSame([], ScheduleSolver::violations($input, $r['proposals']), "clock $clock");
            $this->assertFalse($r['stats']['optimal'], "clock $clock");
        }
    }

    /** Every team: one student in 8 events of 30 min whose 40 slots all start in a 42-minute window. */
    private static function wideWindowTournament(): array
    {
        $input = ['events' => [], 'teams' => []];
        for ($e = 0; $e < 8; $e++) {
            $slots = [];
            for ($k = 0; $k < 40; $k++) {
                $m = 540 + 6 * ($k % 8);
                $slots[] = ['startTime' => "E$e-$k", 'startMin' => $m, 'endMin' => $m + 30, 'capacity' => 0];
            }
            $input['events']["e$e"] = ['fullName' => "N$e", 'length' => 30, 'passingTime' => 0, 'timeslots' => $slots];
        }
        for ($t = 1; $t <= 40; $t++) {
            $input['teams'][(string) $t] = self::team(['S' => array_map(fn ($e) => "N$e", range(0, 7))]);
        }

        return $input;
    }

    /** Events shaped like a real definition (name, length, first start, step, slots, capacity) and synthetic teams. */
    private static function realisticTournament(int $seed, int $teams = 84): array
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $shape = [['A', 30, 552, 6, 42, 2], ['B', 20, 550, 20, 20, 4], ['C', 25, 540, 45, 2, 50], ['D', 20, 632, 6, 32, 3],
            ['E', 45, 540, 20, 14, 4], ['F', 30, 558, 6, 41, 2], ['G', 15, 595, 15, 11, 8], ['H', 20, 540, 20, 4, 18]];
        $input = ['events' => [], 'teams' => [], 'blockedIntervalsByTeam' => []];
        foreach ($shape as [$name, $len, $first, $step, $n, $cap]) {
            $slots = [];
            for ($i = 0; $i < $n; $i++) {
                $m = $first + $step * $i;
                $slots[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = $cap;
            }
            $input['events'][$name] = self::event($name, $len, $slots);
        }
        $names = array_merge(array_column($shape, 0), ['X1', 'X2', 'X3', 'X4', 'X5', 'X6', 'X7', 'X8', 'X9', 'X10']);   // X*: block events
        for ($t = 1; $t <= $teams; $t++) {
            $students = array_fill(0, 12, []);
            foreach ($names as $ev) {
                foreach ($rng->pickArrayKeys($students, 2) as $s) {
                    $students[$s][] = $ev;
                }
            }
            $input['teams'][(string) $t] = ['students' => array_map(fn ($i, $e) => ['name' => "S$i", 'events' => $e], array_keys($students), $students)];
            foreach (array_slice($names, 8) as $x) {
                $m = 540 + 10 * $rng->getInt(0, 20);
                $input['blockedIntervalsByTeam'][(string) $t][] = ['start' => $m, 'end' => $m + 30, 'eventFullName' => $x];
            }
        }
        return $input;
    }

    // ── apply plan ──

    public function testApplyPlanWritesOnlyChangesAndCountsThem(): void
    {
        $events = ['10' => ['fieldId' => 10, 'fullName' => 'Oral'], '11' => ['fieldId' => 11, 'fullName' => 'Written'], '12' => ['fieldId' => 12, 'fullName' => 'Rocks']];
        $teams = [
            '1' => ['selfScheduleSubmissionId' => 50, 'students' => [['events' => ['Oral', 'Written']]]],
            '2' => ['selfScheduleSubmissionId' => null, 'students' => [['events' => ['Oral']]]],
        ];
        $result = ['proposals' => ['1' => ['10' => '09:00', '11' => null, '12' => null], '2' => ['10' => '09:20', '11' => null, '12' => null]]];
        $existing = ['1' => ['10' => '09:00:selected', '11' => '10:00:selected', '12' => '']];
        $plan = SchedulesolverModel::planApply($teams, $events, $result, $existing);

        $this->assertSame([
            ['team' => '1', 'fieldId' => 11, 'value' => '', 'old' => '10:00:selected'],          // not placed: the stale pick is cleared
            ['team' => '1', 'fieldId' => 12, 'value' => 'Will not participate', 'old' => ''],
            ['team' => '2', 'fieldId' => 10, 'value' => '09:20:selected', 'old' => ''],
            ['team' => '2', 'fieldId' => 11, 'value' => 'Will not participate', 'old' => ''],
            ['team' => '2', 'fieldId' => 12, 'value' => 'Will not participate', 'old' => ''],
        ], $plan['writes'], 'team 1 Oral is unchanged and not written');
        $this->assertSame([1, 0, 1, 3, 1], [$plan['slots'], $plan['changed'], $plan['cleared'], $plan['notParticipating'], $plan['newEntries']]);

        // A stored value that changes after the page was shown gives another fingerprint
        $existing['1']['10'] = '09:20:selected';
        $other = SchedulesolverModel::planApply($teams, $events, $result, $existing);
        $this->assertNotSame($plan['fingerprint'], $other['fingerprint']);
        $this->assertSame(1, $other['changed']);
    }

    public function testATeamNeedsTheEventsItsStudentsHaveUnlessItsShowRuleHidesTheQuestion(): void
    {
        $ev = self::event('Rocks', 20, ['10:00' => 1]);
        $this->assertSame(ScheduleSolver::NEEDED, ScheduleSolver::need(self::team(['A' => ['Rocks']]), '1', $ev));
        $this->assertSame(ScheduleSolver::NO_STUDENT, ScheduleSolver::need(self::team(['A' => ['Oral']]), '1', $ev));
        $hidden = self::team(['A' => ['Rocks']]) + ['notShown' => ['1' => 'Shown when "Bring rocks?" is "Yes"']];
        $this->assertSame(ScheduleSolver::NOT_SHOWN, ScheduleSolver::need($hidden, '1', $ev));
        $this->assertSame(ScheduleSolver::NOT_SHOWN, ScheduleSolver::need(['notShown' => ['1' => 'x']] + self::team(['A' => ['Oral']]), '1', $ev), 'hidden comes before "no student"');
        $this->assertSame(ScheduleSolver::NEEDED, ScheduleSolver::need($hidden, '2', $ev), 'notShown is per event');
    }

    public function testTheSolverPlacesNoEventAShowRuleHidesAndItsPlaceGoesToAnotherTeam(): void
    {
        $in = ['events' => ['1' => self::event('Rocks', 20, ['10:00' => 1])], 'teams' => [
            '1' => self::team(['A' => ['Rocks']]) + ['notShown' => ['1' => 'Shown when "Bring rocks?" is "Yes"']],
            '2' => self::team(['B' => ['Rocks']]),
        ]];
        $r = self::solve($in);
        $this->assertNull($r['proposals']['1']['1']);
        $this->assertSame('10:00', $r['proposals']['2']['1'], 'the one place goes to the team that needs it');
        $this->assertSame([], $r['conflicts'], 'a hidden cell is not a conflict');
        $this->assertSame('solved', $r['status']);
        $this->assertSame(['team 1: placed in 1, which its show rule hides.'], ScheduleSolver::violations($in, ['1' => ['1' => '10:00'], '2' => ['1' => null]]));
    }

    public function testApplyPlanRemovesAPickAShowRuleHidesAsARuleChange(): void
    {
        $events = ['10' => ['fieldId' => 10, 'fullName' => 'Rocks'], '11' => ['fieldId' => 11, 'fullName' => 'Oral']];
        $teams = [
            '1' => ['selfScheduleSubmissionId' => 50, 'students' => [['events' => ['Rocks']]], 'notShown' => ['10' => 'rule', '11' => 'rule']],
            '2' => ['selfScheduleSubmissionId' => null, 'students' => [['events' => ['Oral']]], 'notShown' => ['10' => 'rule']],
        ];
        $result = ['proposals' => ['1' => ['10' => null, '11' => null], '2' => ['10' => null, '11' => '09:00']]];
        $existing = ['1' => ['10' => '10:00:selected', '11' => 'Will not participate']];
        $plan = SchedulesolverModel::planApply($teams, $events, $result, $existing);
        $this->assertSame([
            ['team' => '1', 'fieldId' => 10, 'value' => '', 'old' => '10:00:selected', 'rule' => true],
            ['team' => '1', 'fieldId' => 11, 'value' => '', 'old' => 'Will not participate', 'rule' => true],   // a hidden question has no answer at all
            ['team' => '2', 'fieldId' => 11, 'value' => '09:00:selected', 'old' => ''],                          // team 2's hidden Rocks: nothing stored, nothing written
        ], $plan['writes']);
        $this->assertSame([1, 0, 0, 2, 1], [$plan['slots'], $plan['cleared'], $plan['notParticipating'], $plan['notShown'], $plan['newEntries']]);
        $this->assertSame(0, $plan['assumed']);

        // A timeslot for a question assumed shown (the deciding question unanswered) is written, and counted
        $teams['2']['assumed'] = ['11' => 'Bring rocks?'];
        $this->assertSame(1, SchedulesolverModel::planApply($teams, $events, $result, $existing)['assumed']);
    }

    // ── settings checks (the editor repeats these messages: form-definition-editor.js solverProblems) ──

    public function testSolverSettingsMessages(): void
    {
        $options = ['Oral Argument', 'Written Advocacy'];
        $this->assertSame([], SolverConfig::errors([], null, ''));
        $this->assertSame([], SolverConfig::errors([
            'teamCutoffs' => [['maxTeamNumber' => 40, 'latestStartTime' => '12:32']],
        ], $options, 'Events'));

        $this->assertSame([
            'Cutoff rule 1: enter both the highest team number and the latest start time.',
            'Cutoff rule 2: “1.5” is not a team number: enter a whole number from 1.',
            'Cutoff rule 3: “25:00” is not a time: enter it as HH:MM.',
        ], SolverConfig::errors([
            'teamCutoffs' => [['maxTeamNumber' => 40, 'latestStartTime' => ''], ['maxTeamNumber' => '1.5', 'latestStartTime' => '9:00'], ['maxTeamNumber' => 3, 'latestStartTime' => '25:00']],
        ], $options, 'Events'));

        $this->assertSame(['The solver settings are not valid (not lists). Reload the page and set them up again.'], SolverConfig::errors(['teamCutoffs' => 'x']));
        $this->assertSame(570, SolverConfig::minutes('9:30'));
        $this->assertNull(SolverConfig::minutes('9.30'));
    }
}
