<?php

use Joomla\Component\Regforms\Administrator\Service\ScheduleSolver;
use Joomla\Component\Regforms\Site\Service\PairRule;
use PHPUnit\Framework\TestCase;

/**
 * Pins in the Schedule Solver (plan Phase 7, U11; admin/src/Service/ScheduleSolver.php): a pinned cell keeps its time,
 * the search places everything else around it, and the rules a pin itself breaks are returned, named, per pin.
 */
class SolverPinsTest extends TestCase
{
    /** An event: slots as "HH:MM" => capacity. */
    private static function event(string $name, int $length, array $slots, int $passingTime = 0, bool $required = true, bool $allow = false): array
    {
        $ts = [];
        foreach ($slots as $start => $cap) {
            [$h, $m] = array_map('intval', explode(':', $start));
            $ts[] = ['startTime' => $start, 'startMin' => $h * 60 + $m, 'endMin' => $h * 60 + $m + $length, 'capacity' => $cap];
        }

        return ['fullName' => $name, 'label' => $name, 'length' => $length, 'passingTime' => $passingTime, 'required' => $required,
            'allowConflicts' => $allow, 'timeslots' => $ts];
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

    public function testAPinnedCellKeepsItsTimeAndTheTeamsOtherEventsMoveAroundIt(): void
    {
        $input = [
            'events' => ['one' => self::event('One', 30, ['09:00' => 0, '09:30' => 0]), 'two' => self::event('Two', 30, ['09:00' => 0, '09:30' => 0])],
            'teams' => ['1' => self::team(['Ann #7' => ['One', 'Two']])],
        ];
        $free = self::solve($input);
        $this->assertSame(['one' => '09:00', 'two' => '09:30'], $free['proposals'][1]);
        $r = self::solve($input + ['pins' => ['1' => ['one' => '09:30']]]);
        $this->assertSame(['one' => '09:30', 'two' => '09:00'], $r['proposals'][1]);
        // A pin that leaves another event of the student no time says so
        $tight = self::solve(['events' => ['one' => self::event('One', 30, ['09:00' => 0]), 'two' => self::event('Two', 30, ['09:00' => 0])]] + $input + ['pins' => ['1' => ['one' => '09:00']]]);
        $this->assertSame('All slots conflict with a block event or a pinned time, or its passing time, for a participating student.', $tight['conflicts'][1]['two']);
        $this->assertSame(['1' => ['one' => '09:30']], $r['pinned']);
        $this->assertSame([], $r['pinProblems']);
        $this->assertSame(1, $r['stats']['pinned']);
        $this->assertSame(2, $r['stats']['cellsAssigned']);
        $this->assertSame('solved', $r['status']);
    }

    public function testAPinTakesItsPlaceAndAFullSlotNamesThePins(): void
    {
        $events = ['oa' => self::event('Oral', 15, ['09:00' => 1, '09:20' => 1])];
        $teams = ['1' => self::team(['A' => ['Oral']]), '2' => self::team(['B' => ['Oral']]), '3' => self::team(['C' => ['Oral']])];
        $r = self::solve(['events' => $events, 'teams' => $teams, 'pins' => ['3' => ['oa' => '09:00']]]);
        $this->assertSame('09:00', $r['proposals'][3]['oa']);
        $this->assertNotContains('09:00', [$r['proposals'][1]['oa'], $r['proposals'][2]['oa']], 'the pin\'s place is taken');
        // Both slots pinned: nothing left, and the reason names the pins
        $r = self::solve(['events' => $events, 'teams' => $teams, 'pins' => ['2' => ['oa' => '09:20'], '3' => ['oa' => '09:00']]]);
        $this->assertSame('Every timeslot is already taken, by pinned teams or by entries the solver does not schedule.', $r['conflicts'][1]['oa']);
        $this->assertSame([], $r['pinProblems']);
    }

    /** Decision 21: a pin that breaks a rule is kept and the rule is named, for each pin involved. */
    public function testAPinThatBreaksARuleIsKeptAndTheRuleIsNamed(): void
    {
        $events = ['one' => self::event('One', 30, ['09:00' => 1, '10:00' => 1], 10), 'two' => self::event('Two', 30, ['09:20' => 0, '11:00' => 0])];
        $block = ['1' => [['start' => 540, 'end' => 570, 'passingTime' => 0, 'eventFullName' => 'Block', 'startTime' => '09:00']]];
        $teams = ['1' => self::team(['Ann #7' => ['One', 'Two', 'Block']]), '2' => self::team(['Ben' => ['One']])];

        // Over a block event; Two is placed by the search, away from both
        $r = self::solve(['events' => $events, 'teams' => $teams, 'blockedIntervalsByTeam' => $block, 'pins' => ['1' => ['one' => '09:00']]]);
        $this->assertSame(['one' => '09:00', 'two' => '11:00'], $r['proposals'][1]);
        $this->assertSame(['1' => ['one' => ['"One" at 09:00 overlaps the block event Block at 09:00 for Ann.']]], $r['pinProblems']);

        // Two pins too close for one student: both carry it (passing time: the larger, 10)
        $r = self::solve(['events' => $events, 'teams' => $teams, 'pins' => ['1' => ['one' => '10:00', 'two' => '09:20']]]);
        $this->assertSame([], $r['pinProblems'], 'exactly the passing time is allowed');
        $r = self::solve(['events' => ['one' => self::event('One', 30, ['09:00' => 1, '09:55' => 1], 10)] + $events, 'teams' => $teams, 'pins' => ['1' => ['one' => '09:55', 'two' => '09:20']]]);
        $text = '"Two" at 09:20 and "One" at 09:55 are 5 min apart for Ann; passing time needs 10 min.';
        $this->assertEquals(['1' => ['one' => [$text], 'two' => [$text]]], $r['pinProblems']);

        // Two teams pinned to a slot with one place
        $r = self::solve(['events' => $events, 'teams' => $teams, 'pins' => ['1' => ['one' => '10:00'], '2' => ['one' => '10:00']]]);
        $text = '"One" at 10:00 has 2 teams for 1 place.';
        $this->assertSame(['1' => ['one' => [$text]], '2' => ['one' => [$text]]], $r['pinProblems']);

        // A team-number cutoff
        $r = self::solve(['events' => $events, 'teams' => $teams, 'cutoffs' => [['maxTeamNumber' => 1, 'latestStartMin' => 570]], 'pins' => ['1' => ['one' => '10:00']]]);
        $this->assertSame(['1' => ['one' => ['"One" at 10:00 starts after 09:30, the latest start for teams up to 1.']]], $r['pinProblems']);

        // A slot with no place left for the solver (taken by entries it does not schedule)
        $full = $events;
        $full['one']['timeslots'][1]['full'] = true;
        $r = self::solve(['events' => $full, 'teams' => $teams, 'pins' => ['1' => ['one' => '10:00']]]);
        $this->assertSame(['1' => ['one' => ['"One" at 10:00 has no place left (taken by entries the solver does not schedule).']]], $r['pinProblems']);
        $this->assertSame('09:00', $r['proposals'][2]['one'], 'the search never uses a full slot');
    }

    public function testAPinnedPairedTeamFixesItsPartnersTimes(): void
    {
        $input = [
            'events' => ['a' => self::event('A', 40, ['09:00' => 1, '09:20' => 1, '10:00' => 1])],
            'teams' => ['3' => self::team(['C' => ['A']]), '4' => self::team(['D' => ['A']])],
            'pairs' => [['3', '4']],
            'pairEvents' => ['a'],
        ];
        $r = self::solve($input + ['pins' => ['3' => ['a' => '10:00']]]);
        $this->assertSame(['3' => ['a' => '10:00'], '4' => ['a' => null]], $r['proposals']);
        $this->assertSame('No timeslot left that follows the pair rule with paired team 3\'s pinned time.', $r['conflicts'][4]['a']);
        $r = self::solve($input + ['pins' => ['3' => ['a' => '09:00']]]);
        $this->assertSame('09:20', $r['proposals'][4]['a']);
        // Both pinned apart: the pair rule is the pins' problem
        $r = self::solve($input + ['pins' => ['3' => ['a' => '09:00'], '4' => ['a' => '10:00']]]);
        $text = '"A" at 09:00 (main team 3) and at 10:00 (alternate team 4): the times break the pair rule (no overlap, alternate after main is not allowed).';
        $this->assertSame(['3' => ['a' => [$text]], '4' => ['a' => [$text]]], $r['pinProblems']);
    }

    /** A pin over a conflict its event allows (U10) is an accepted conflict, not a problem. */
    public function testAPinInAnAllowedConflictIsAcceptedNotAProblem(): void
    {
        $r = self::solve([
            'events' => ['one' => self::event('One', 30, ['09:00' => 0, '10:00' => 0], 0, true, true)],
            'teams' => ['1' => self::team(['Ann' => ['One', 'Block']])],
            'blockedIntervalsByTeam' => ['1' => [['start' => 540, 'end' => 570, 'eventFullName' => 'Block', 'startTime' => '09:00']]],
            'pins' => ['1' => ['one' => '09:00']],
        ]);
        $this->assertSame([], $r['pinProblems']);
        $this->assertCount(1, $r['acceptedConflicts'][1]['one']);
    }

    /** The pin dialog: what pinning a cell at each time would break against the other pins and the block events. */
    public function testPinCheckNamesWhatAPinWouldBreak(): void
    {
        $input = [
            'events' => ['one' => self::event('One', 30, ['09:00' => 1, '10:00' => 1]), 'two' => self::event('Two', 30, ['09:00' => 0], 0, true, true)],
            'teams' => ['1' => self::team(['Ann #3' => ['One', 'Two', 'Block']]), '2' => self::team(['Ben' => ['One']])],
            'blockedIntervalsByTeam' => ['1' => [['start' => 540, 'end' => 570, 'eventFullName' => 'Block', 'startTime' => '09:00']]],
        ];
        $other = ['2' => ['one' => '10:00']];
        $this->assertSame(['problems' => ['"One" at 09:00 overlaps the block event Block at 09:00 for Ann.'], 'accepted' => []],
            ScheduleSolver::pinCheck($input, $other + ['1' => ['one' => '09:00']], '1', 'one'));
        $this->assertSame(['problems' => ['"One" at 10:00 has 2 teams for 1 place.'], 'accepted' => []],
            ScheduleSolver::pinCheck($input, $other + ['1' => ['one' => '10:00']], '1', 'one'));
        // Two allows conflicts: over the block event it is accepted, not a problem
        $this->assertSame(['problems' => [], 'accepted' => ['"Two" at 09:00 overlaps the block event Block at 09:00 for Ann (allowed).']],
            ScheduleSolver::pinCheck($input, ['1' => ['two' => '09:00']], '1', 'two'));
        // Only the cell asked about: team 2's own problems are not listed for team 1
        $this->assertSame(['problems' => [], 'accepted' => []], ScheduleSolver::pinCheck($input, ['2' => ['one' => '10:00'], '1' => ['one' => '10:00']] + [], '9', 'one'));
    }

    /** A slot with no place left (held by entries the solver does not schedule) is never used, not even for an allowed conflict. */
    public function testAFullSlotIsNeverUsedEvenForAnAllowedConflict(): void
    {
        $events = ['one' => self::event('One', 30, ['09:00' => 1, '09:30' => 0], 0, true, true)];
        $events['one']['timeslots'][0]['full'] = true;
        $r = self::solve([
            'events' => $events,
            'teams' => ['1' => self::team(['Ann' => ['One', 'Block']])],
            'blockedIntervalsByTeam' => ['1' => [['start' => 570, 'end' => 600, 'eventFullName' => 'Block', 'startTime' => '09:30']]],
        ]);
        $this->assertSame('09:30', $r['proposals'][1]['one'], 'the free 09:00 is full: the allowed conflict at 09:30 is the only place');
        $this->assertSame(1, $r['stats']['placedInConflict']);
    }

    public function testAPinTheSolverCannotKeepIsRefusedLoudly(): void
    {
        $base = ['events' => ['one' => self::event('One', 30, ['09:00' => 0]), 'two' => self::event('Two', 30, ['09:00' => 0])],
            'teams' => ['1' => self::team(['Ann' => ['One']])]];
        foreach ([['1' => ['one' => '10:00']], ['1' => ['two' => '09:00']], ['9' => ['one' => '09:00']], ['1' => ['three' => '09:00']]] as $pins) {
            try {
                self::solve($base + ['pins' => $pins]);
                $this->fail('accepted ' . json_encode($pins));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('not a timeslot of an event the team needs', $e->getMessage());
            }
        }
    }

    /**
     * Random instances with random pins: the pins keep their times, nothing the search places breaks a rule with
     * anything, and only rules broken by pins alone remain (named on those pins). On instances small enough, the
     * search places as many of the other cells (required first) as an exhaustive search with the pins fixed.
     */
    public function testPinnedProposalsKeepTheRulesAroundThePinsAndStayOptimal(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(20261214));
        $compared = $withProblems = 0;
        for ($n = 0; $n < 400; $n++) {
            $events = [];
            foreach (['A', 'B', 'C'] as $k => $name) {
                $slots = [];
                foreach (range(0, $rng->getInt(0, 2)) as $_) {
                    $m = 540 + 10 * $rng->getInt(0, 6);
                    $slots[sprintf('%02d:%02d', intdiv($m, 60), $m % 60)] = $rng->getInt(1, 2);
                }
                $events["e$k"] = self::event($name, 20, $slots, 10 * $rng->getInt(0, 1), $k < 2);
            }
            $teams = [];
            $blocked = [];
            foreach (range(1, $rng->getInt(2, 4)) as $t) {
                $picked = array_values(array_filter(['A', 'B', 'C'], fn () => $rng->getInt(0, 1) === 1));
                $teams[(string) $t] = self::team(["S$t" => $rng->getInt(0, 2) ? $picked : array_merge($picked, ['Block'])]);
                $start = 540 + 10 * $rng->getInt(0, 6);
                $blocked[(string) $t] = [['start' => $start, 'end' => $start + 20, 'passingTime' => 0, 'eventFullName' => 'Block', 'startTime' => 'b']];
            }
            $cells = $pins = [];
            foreach ($teams as $t => $team) {
                foreach ($events as $ek => $ev) {
                    if (!in_array($ev['fullName'], $team['students'][0]['events'], true)) continue;
                    if ($rng->getInt(0, 2) === 0) {
                        $pins[(string) $t][$ek] = $ev['timeslots'][$rng->getInt(0, count($ev['timeslots']) - 1)]['startTime'];
                    } else {
                        $cells[] = [(string) $t, $ek];
                    }
                }
            }
            $input = ['events' => $events, 'teams' => $teams, 'blockedIntervalsByTeam' => $blocked, 'pairs' => $rng->getInt(0, 1) ? [['1', '2']] : [],
                'pairEvents' => ['e0'], 'pairAllow' => ['overlapAfter' => (bool) $rng->getInt(0, 1), 'apartAfter' => (bool) $rng->getInt(0, 1), 'overlapBefore' => (bool) $rng->getInt(0, 1)], 'cutoffs' => [['maxTeamNumber' => 1, 'latestStartMin' => 580]], 'pins' => $pins];
            $r = self::solve($input);
            foreach ($pins as $t => $byEvent) {
                foreach ($byEvent as $ek => $start) {
                    $this->assertSame($start, $r['proposals'][$t][$ek], "instance $n: pin moved");
                }
            }
            $this->assertTrue(self::keepsRulesAround($input, $r['proposals'], $pins), "instance $n: " . json_encode($input) . ' => ' . json_encode($r['proposals']));
            $withProblems += $r['pinProblems'] ? 1 : 0;
            if (count($cells) > 7) continue;
            $this->assertSame(self::exhaustive($input, $cells, $pins), self::unplaced($input, $r['proposals']), "instance $n: " . json_encode($input));
            $compared++;
        }
        $this->assertGreaterThan(250, $compared, 'too few instances compared');
        $this->assertGreaterThan(40, $withProblems, 'too few instances with a pin that breaks a rule');
    }

    /** [required unplaced, optional unplaced] */
    private static function unplaced(array $input, array $proposals): array
    {
        $out = [0, 0];
        foreach ($input['teams'] as $t => $team) {
            foreach ($input['events'] as $ek => $ev) {
                if (in_array($ev['fullName'], $team['students'][0]['events'], true) && ($proposals[$t][$ek] ?? null) === null) $out[$ev['required'] ? 0 : 1]++;
            }
        }
        return $out;
    }

    /**
     * The rules, written apart from the solver's check, for every pair of placements that is not two pins: capacity
     * (the cells that are not pins fit in the places the pins leave), a student's events and block events at least the
     * larger passing time apart, cutoffs, pair quarter-overlap.
     */
    private static function keepsRulesAround(array $input, array $proposals, array $pins): bool
    {
        $isPin = fn ($t, $ek) => isset($pins[$t][$ek]);
        $placed = [];
        $free = $pinned = [];
        foreach ($proposals as $t => $byEvent) {
            foreach ($byEvent as $ek => $start) {
                if ($start === null) continue;
                $ev = $input['events'][$ek];
                $ts = array_values(array_filter($ev['timeslots'], fn ($x) => $x['startTime'] === $start))[0];
                $isPin((string) $t, $ek) ? $pinned[$ek][$start] = ($pinned[$ek][$start] ?? 0) + 1 : $free[$ek][$start] = ($free[$ek][$start] ?? 0) + 1;
                if (($free[$ek][$start] ?? 0) > max(0, $ts['capacity'] - ($pinned[$ek][$start] ?? 0)) && !$isPin((string) $t, $ek)) return false;
                if (!$isPin((string) $t, $ek)) {
                    foreach ($input['cutoffs'] ?? [] as $c) {
                        if ((int) $t <= $c['maxTeamNumber'] && $ts['startMin'] > $c['latestStartMin']) return false;
                    }
                    foreach ($input['blockedIntervalsByTeam'][$t] ?? [] as $b) {
                        if (in_array('Block', $input['teams'][$t]['students'][0]['events'], true) && in_array($ev['fullName'], $input['teams'][$t]['students'][0]['events'], true)
                            && max($b['start'] - $ts['endMin'], $ts['startMin'] - $b['end']) < $ev['passingTime']) return false;
                    }
                }
                $placed[] = [(string) $t, $ek, $ts['startMin'], $ts['endMin'], $ev['passingTime']];
            }
        }
        // capacity again, now that every pin is counted (a free cell placed before a pin was counted against fewer)
        foreach ($free as $ek => $byStart) {
            foreach ($byStart as $start => $count) {
                $ts = array_values(array_filter($input['events'][$ek]['timeslots'], fn ($x) => $x['startTime'] === $start))[0];
                if ($count > max(0, $ts['capacity'] - ($pinned[$ek][$start] ?? 0))) return false;
            }
        }
        foreach ($placed as $x => [$t1, $e1, $s1, $f1, $p1]) {
            foreach (array_slice($placed, $x + 1) as [$t2, $e2, $s2, $f2, $p2]) {
                if ($t1 !== $t2 || ($isPin($t1, $e1) && $isPin($t2, $e2))) continue;
                if (($s2 >= $f1 ? $s2 - $f1 : $s1 - $f2) < max($p1, $p2)) return false;   // one student per team here
            }
        }
        foreach ($input['pairs'] ?? [] as [$a, $b]) {
            $sa = $proposals[$a]['e0'] ?? null;
            $sb = $proposals[$b]['e0'] ?? null;
            if ($sa === null || $sb === null || ($isPin($a, 'e0') && $isPin($b, 'e0'))) continue;
            $slot = fn ($s) => array_values(array_filter($input['events']['e0']['timeslots'], fn ($x) => $x['startTime'] === $s))[0];
            [$ma, $mb] = [$slot($sa), $slot($sb)];
            if (!PairRule::allowed($ma['startMin'], $ma['endMin'], $mb['startMin'], $mb['endMin'], 20, PairRule::allow($input['pairAllow'] ?? null))) return false;
        }
        return true;
    }

    /** The best [required, optional] unplaced of the cells that are not pins, with the pins fixed. */
    private static function exhaustive(array $input, array $cells, array $pins): array
    {
        $best = [PHP_INT_MAX, PHP_INT_MAX];
        $proposals = [];
        foreach ($input['teams'] as $t => $_) {
            foreach ($input['events'] as $ek => $_e) $proposals[(string) $t][$ek] = $pins[(string) $t][$ek] ?? null;
        }
        $rec = function (int $idx) use (&$rec, &$best, &$proposals, $cells, $input, $pins): void {
            if (!self::keepsRulesAround($input, $proposals, $pins)) return;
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
}
