<?php

use Joomla\Component\Regforms\Administrator\Service\ScheduleSolver;
use Joomla\Component\Regforms\Site\Service\ScheduleConflicts;
use PHPUnit\Framework\TestCase;

/**
 * Schedule conflicts (plan Phase 7, U10): the finder the server check, the import and the admin flags read
 * (site/src/Service/ScheduleConflicts.php), and the Schedule Solver's allowed conflicts.
 */
class ScheduleConflictsTest extends TestCase
{
    /** Oral (15 min) and Mock (30 min); Ann: Oral + Written (block event Mon 09:00, 20 min); Ben: Oral + Mock. */
    private static function fields(bool $allowOral = false, bool $allowMock = false): array
    {
        return [
            10 => ['label' => 'Oral Argument', 'fullName' => 'Oral Argument', 'length' => 15, 'allow' => $allowOral],
            11 => ['label' => 'Mock Trial', 'fullName' => 'Mock Trial', 'length' => 30, 'allow' => $allowMock],
        ];
    }

    private const STUDENTS = [['name' => 'Ann', 'events' => ['Oral Argument', 'Written Advocacy']], ['name' => 'Ben', 'events' => ['Oral Argument', 'Mock Trial']]];
    private const BLOCKS = [['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'startTime' => 'Mon 09:00', 'length' => 20]];

    public function testTimesAndPicksAreReadAsTheWidgetReadsThem(): void
    {
        $this->assertSame(540, ScheduleConflicts::minutes('09:00'));
        $this->assertSame(5 * 1440 + 570, ScheduleConflicts::minutes('Sat 09:30'));
        $this->assertSame(1440 + 600, ScheduleConflicts::minutes('Tues. 10:00'));
        $this->assertSame(['Mon 09:00'], ScheduleConflicts::picks('Mon 09:00:selected'));
        // Availability: a time marked "not available" is not taken
        $this->assertSame(['09:00', '09:30'], ScheduleConflicts::picks('09:00:preferred | 09:30:if_needed | 10:00:not_available'));
        $this->assertSame([], ScheduleConflicts::picks('Will not participate'));
        $this->assertSame([], ScheduleConflicts::picks(''));
    }

    public function testABlockEventConflictsOnlyForStudentsInBothAndOnlyWhenTheTimesOverlap(): void
    {
        $find = fn (string $oral) => ScheduleConflicts::find(self::fields(), [10 => [$oral]], self::STUDENTS, self::BLOCKS);
        $c = $find('Mon 09:00');
        $this->assertCount(1, $c);
        $this->assertSame(['field' => 10, 'slot' => 'Mon 09:00', 'students' => ['Ann'], 'allowed' => false,
            'with' => ['kind' => 'block', 'name' => 'Written Advocacy', 'abbreviation' => 'WA', 'startTime' => 'Mon 09:00']], $c[0]);
        $this->assertSame('"Oral Argument" at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for Ann', ScheduleConflicts::describe($c[0], self::fields()));
        $this->assertSame(['10|Mon 09:00'], ScheduleConflicts::keys($c[0]));
        // 09:20 starts as the block event ends: touching is not overlapping (passing time stays a warning)
        $this->assertSame([], $find('Mon 09:20'));
        // Another day
        $this->assertSame([], $find('Tue 09:00'));
    }

    public function testTwoQuestionsConflictForAStudentInBothAndEitherAllowingIsEnough(): void
    {
        $picks = [10 => ['Mon 09:30'], 11 => ['Mon 09:30']];
        foreach ([[false, false, false], [true, false, true], [false, true, true]] as [$oral, $mock, $allowed]) {
            $c = ScheduleConflicts::find(self::fields($oral, $mock), $picks, self::STUDENTS, []);
            $this->assertCount(1, $c, 'listed once');
            $this->assertSame(['Ben'], $c[0]['students']);
            $this->assertSame($allowed, $c[0]['allowed'], "allow oral $oral, mock $mock");
            $this->assertSame(['10|Mon 09:30', '11|Mon 09:30'], ScheduleConflicts::keys($c[0]));
        }
        // Availability answers are not placements: only block events count there
        $this->assertSame([], ScheduleConflicts::find(self::fields(), $picks, self::STUDENTS, [], false));
        // Teammates may be in two events at once
        $this->assertSame([], ScheduleConflicts::find(self::fields(), $picks, [['name' => 'Ann', 'events' => ['Oral Argument']], ['name' => 'Ben', 'events' => ['Mock Trial']]], []));
    }

    // ── the Schedule Solver ──

    private static function event(string $name, int $length, array $slots, bool $allow = false, int $passing = 0): array
    {
        $ts = [];
        foreach ($slots as $start => $cap) {
            [$h, $m] = array_map('intval', explode(':', $start));
            $ts[] = ['startTime' => $start, 'startMin' => $h * 60 + $m, 'endMin' => $h * 60 + $m + $length, 'capacity' => $cap];
        }
        return ['fullName' => $name, 'label' => $name, 'length' => $length, 'passingTime' => $passing, 'timeslots' => $ts] + ($allow ? ['allowConflicts' => true] : []);
    }

    private static function team(array $students): array
    {
        return ['students' => array_map(fn ($n, $e) => ['name' => $n, 'events' => $e], array_keys($students), $students)];
    }

    private static function solve(array $input): array
    {
        return (new ScheduleSolver(5.0))->solve($input);
    }

    public function testTheSolverUsesAnAllowedConflictOnlyForAnEventItCannotPlaceOtherwise(): void
    {
        $block = ['blockedIntervalsByTeam' => ['1' => [['start' => 540, 'end' => 570, 'eventFullName' => 'Block', 'startTime' => '09:00']]],
            'teams' => ['1' => self::team(['A' => ['Self', 'Block']])]];
        // A time without a conflict exists: it is taken, allowed or not
        foreach ([false, true] as $allow) {
            $r = self::solve(['events' => ['e' => self::event('Self', 20, ['09:00' => 0, '10:00' => 0], $allow)]] + $block);
            $this->assertSame('10:00', $r['proposals'][1]['e']);
            $this->assertSame(0, $r['stats']['placedInConflict']);
            $this->assertSame([], $r['acceptedConflicts']);
        }
        // Only a conflicting time: unplaced unless the event allows conflicts, then placed and flagged
        $r = self::solve(['events' => ['e' => self::event('Self', 20, ['09:00' => 0])]] + $block);
        $this->assertNull($r['proposals'][1]['e']);
        $r = self::solve(['events' => ['e' => self::event('Self', 20, ['09:00' => 0], true)]] + $block);
        $this->assertSame('09:00', $r['proposals'][1]['e']);
        $this->assertSame('solved', $r['status']);
        $this->assertSame([1, 1, 0], [$r['stats']['cellsAssigned'], $r['stats']['placedInConflict'], $r['stats']['cellsInfeasible']]);
        $c = $r['acceptedConflicts'][1]['e'];
        $this->assertCount(1, $c);
        $this->assertSame(['A', -20, 'the block event Block at 09:00'], [$c[0]['student'], $c[0]['gap'], $c[0]['with']]);
    }

    public function testBetweenTwoEventsEitherAllowingIsEnoughAndBothCellsAreFlagged(): void
    {
        $team = ['teams' => ['1' => self::team(['A' => ['One', 'Two']])]];
        $r = self::solve(['events' => ['e1' => self::event('One', 30, ['09:00' => 0]), 'e2' => self::event('Two', 30, ['09:15' => 0])]] + $team);
        $this->assertSame(1, $r['stats']['cellsAssigned']);
        foreach ([[true, false], [false, true]] as [$a1, $a2]) {
            $r = self::solve(['events' => ['e1' => self::event('One', 30, ['09:00' => 0], $a1), 'e2' => self::event('Two', 30, ['09:15' => 0], $a2)]] + $team);
            $this->assertSame([2, 1], [$r['stats']['cellsAssigned'], $r['stats']['placedInConflict']], "allow $a1/$a2");
            $this->assertSame('"Two" at 09:15', $r['acceptedConflicts'][1]['e1'][0]['with']);
            $this->assertSame('"One" at 09:00', $r['acceptedConflicts'][1]['e2'][0]['with']);
            $this->assertSame([], ScheduleSolver::violations(['events' => ['e1' => self::event('One', 30, ['09:00' => 0], $a1), 'e2' => self::event('Two', 30, ['09:15' => 0], $a2)]] + $team, $r['proposals']));
        }
        // Passing time is a solver rule: closer than it, an allowed event may still be placed (counted as a conflict)
        $r = self::solve(['events' => ['e1' => self::event('One', 30, ['09:00' => 0], false, 10), 'e2' => self::event('Two', 30, ['09:35' => 0], true)]] + $team);
        $this->assertSame(2, $r['stats']['cellsAssigned']);
        $this->assertSame([5, 10], [$r['acceptedConflicts'][1]['e2'][0]['gap'], $r['acceptedConflicts'][1]['e2'][0]['needed']]);
    }

    public function testAllowedConflictsNeverBreakCapacityCutoffsOrClashesNothingAllows(): void
    {
        // Capacity: one place, two teams
        $r = self::solve(['events' => ['e' => self::event('Self', 20, ['09:00' => 1], true)],
            'teams' => ['1' => self::team(['A' => ['Self']]), '2' => self::team(['B' => ['Self']])]]);
        $this->assertSame([1, 1], [$r['stats']['cellsAssigned'], $r['stats']['cellsInfeasible']]);
        // Cutoff: team 1 may not start after 09:30; the only slot is 10:00
        $r = self::solve(['events' => ['e' => self::event('Self', 20, ['10:00' => 0], true)], 'teams' => ['1' => self::team(['A' => ['Self']])],
            'cutoffs' => [['maxTeamNumber' => 1, 'latestStartMin' => 570]]]);
        $this->assertNull($r['proposals'][1]['e']);
        // A clash between two events that do not allow it stays a rule, whatever a third event allows
        $r = self::solve(['events' => ['e1' => self::event('One', 30, ['09:00' => 0]), 'e2' => self::event('Two', 30, ['09:15' => 0]), 'e3' => self::event('Three', 30, ['11:00' => 0], true)],
            'teams' => ['1' => self::team(['A' => ['One', 'Two', 'Three']])]]);
        $this->assertSame([2, 0], [$r['stats']['cellsAssigned'], $r['stats']['placedInConflict']]);
        $this->assertNotSame([], ScheduleSolver::violations(['events' => ['e1' => self::event('One', 30, ['09:00' => 0]), 'e2' => self::event('Two', 30, ['09:15' => 0])],
            'teams' => ['1' => self::team(['A' => ['One', 'Two']])]], ['1' => ['e1' => '09:00', 'e2' => '09:15']]));
    }

    /**
     * Random instances: with one event allowing conflicts, every cell placed without the setting keeps its slot, the
     * new placements are exactly the cells the conflict-free schedule left out, and the proposal keeps every rule.
     */
    public function testTheSettingOnlyAddsPlacementsAndMovesNothing(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(10));
        $added = 0;
        for ($n = 0; $n < 40; $n++) {
            $events = [];
            foreach (['a' => 'A', 'b' => 'B', 'c' => 'C'] as $key => $name) {
                $slots = [];
                foreach ($rng->pickArrayKeys(['09:00' => 0, '09:20' => 0, '09:40' => 0, '10:00' => 0], $rng->getInt(1, 3)) as $s) {
                    $slots[$s] = $rng->getInt(0, 2);
                }
                $events[$key] = self::event($name, $rng->getInt(15, 40), $slots, false, $rng->getInt(0, 10));
            }
            $teams = [];
            $blocks = [];
            for ($t = 1; $t <= 3; $t++) {
                $st = [];
                for ($s = 0; $s < 2; $s++) {
                    $st["S$t-$s"] = array_values(array_filter(['A', 'B', 'C', 'Block'], fn () => $rng->getInt(0, 1) === 1));
                }
                $teams[(string) $t] = self::team($st);
                $start = 540 + 20 * $rng->getInt(0, 3);
                $blocks[(string) $t] = [['start' => $start, 'end' => $start + 20, 'eventFullName' => 'Block', 'passingTime' => $rng->getInt(0, 5)]];
            }
            $input = ['events' => $events, 'teams' => $teams, 'blockedIntervalsByTeam' => $blocks];
            $off = self::solve($input);
            $allowed = $input;
            $allowed['events']['b']['allowConflicts'] = true;
            $on = self::solve($allowed);
            foreach ($off['proposals'] as $team => $byEvent) {
                foreach ($byEvent as $ev => $slot) {
                    if ($slot !== null) {
                        $this->assertSame($slot, $on['proposals'][$team][$ev], "instance $n: team $team $ev moved");
                    }
                }
            }
            $this->assertSame($off['stats']['cellsAssigned'] + $on['stats']['placedInConflict'], $on['stats']['cellsAssigned'], "instance $n");
            $this->assertSame([], ScheduleSolver::violations($allowed, $on['proposals']), "instance $n");
            $this->assertSame($on['stats']['placedInConflict'] > 0, $on['acceptedConflicts'] !== [], "instance $n");
            $added += $on['stats']['placedInConflict'];
        }
        $this->assertGreaterThan(0, $added, 'no instance used a conflict');
    }
}
