<?php

use Joomla\Component\Regforms\Administrator\Service\ScheduleReport;
use Joomla\Component\Regforms\Site\Service\ScheduleConflicts;
use PHPUnit\Framework\TestCase;

/**
 * The Schedule report (plan Phase 7, U7): admin/src/Service/ScheduleReport.php and the clash finder it reads,
 * ScheduleConflicts::clashes().
 */
class ScheduleReportTest extends TestCase
{
    /** Oral (15 min, passing 5, required), Mock (30 min, passing 10, required), Quiz (10 min, optional). */
    private static function fields(array $over = []): array
    {
        $f = [
            10 => ['label' => 'Oral Argument', 'fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => 5, 'allow' => false, 'required' => true],
            11 => ['label' => 'Mock Trial', 'fullName' => 'Mock Trial', 'abbreviation' => '', 'length' => 30, 'passingTime' => 10, 'allow' => false, 'required' => true],
            12 => ['label' => 'Quiz', 'fullName' => 'Quiz Bowl', 'abbreviation' => 'QB', 'length' => 10, 'passingTime' => 0, 'allow' => false, 'required' => false],
        ];
        foreach ($over as $id => $o) {
            $f[$id] = $o + $f[$id];
        }

        return $f;
    }

    /** Written Advocacy: team 1 at Mon 09:00, teams 2-3 at Mon 10:00 (20 min); Spelling: team 1 at Mon 09:10 (10 min). */
    private const BLOCKS = [
        ['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'length' => 20, 'passingTime' => 0,
            'timeslots' => [['day' => 'Mon', 'startTime' => '09:00', 'teams' => '1'], ['day' => 'Mon', 'startTime' => '10:00', 'teams' => '2-3']]],
        ['fullName' => 'Spelling', 'abbreviation' => '', 'length' => 10, 'passingTime' => 0,
            'timeslots' => [['day' => 'Mon', 'startTime' => '09:10', 'teams' => '1']]],
    ];

    private static function team(array $answers, array $over = []): array
    {
        return $over + ['number' => '1', 'label' => null, 'entryId' => 100, 'answers' => $answers, 'notShown' => [],
            'students' => [['name' => 'Ann', 'events' => ['Oral Argument', 'Written Advocacy']], ['name' => 'Ben', 'events' => ['Oral Argument', 'Mock Trial']]]];
    }

    private static function lines(array $row): array
    {
        return array_map(fn ($l) => $l['type'] . ': ' . $l['text'], $row['lines']);
    }

    public function testColumnsAreTheQuestionsInFormOrderThenTheBlockEvents(): void
    {
        $r = ScheduleReport::build(self::fields(), self::BLOCKS, 'single_select', []);
        $this->assertSame(['f10', 'f11', 'f12', 'b0', 'b1'], array_keys($r['columns']));
        $this->assertSame(['OA', 'Mock Trial', 'QB', 'WA', 'Spelling'], array_column($r['columns'], 'short'));
        $this->assertSame([true, true, false, false, false], array_column($r['columns'], 'required'));
        $this->assertSame(['teams' => 0, 'submitted' => 0, 'not_submitted' => 0, 'missing' => 0, 'conflict' => 0, 'conflict_accepted' => 0, 'pair_rule' => 0, 'passing' => 0], $r['totals']);
    }

    public function testCellsShowThePickWillNotParticipateNotShownAndTheTeamsBlockTimes(): void
    {
        $team = self::team([10 => 'Mon 10:00:selected', 11 => 'Will not participate'], ['notShown' => [12 => 'Shown when "Quiz?" is Yes']]);
        $row = ScheduleReport::build(self::fields(), self::BLOCKS, 'single_select', [$team, self::team([], ['number' => '3', 'entryId' => null])])['teams'][0];
        $this->assertSame(['Mon 10:00', 'Will not participate', 'Not shown', 'Mon 09:00', 'Mon 09:10'], array_column($row['cells'], 'text'));
        $this->assertSame(['picked', 'not_participating', 'not_shown', 'block', 'block'], array_column($row['cells'], 'state'));
        $this->assertSame('Shown when "Quiz?" is Yes', $row['cells']['f12']['reason']);
        // No student of the team has Quiz Bowl or Spelling (the cells are shown hatched)
        $this->assertSame([false, false, true, false, true], array_column($row['cells'], 'noStudent'));
        $this->assertSame(2, $row['studentCount']);
    }

    public function testAMissingPickIsFlaggedOnlyForARequiredQuestionTheTeamNeedsShowsAndSubmitted(): void
    {
        $r = ScheduleReport::build(self::fields(), [], 'single_select', [
            self::team([10 => 'Mon 10:00:selected']),                                  // Mock: Ben has it, nothing stored
            self::team([10 => 'Mon 10:00:selected', 11 => 'Will not participate']),    // stored before Ben added it
            self::team([10 => 'Mon 10:00:selected'], ['notShown' => [11 => 'hidden']]),
            self::team([], ['entryId' => null]),                                        // not submitted: no flags, counted
            self::team([10 => 'Mon 10:00:selected', 11 => ''], ['students' => [['name' => 'Ann', 'events' => ['Oral Argument', 'Quiz Bowl']]]]),
        ]);
        $this->assertSame(['missing: "Mock Trial": no time picked; Ben has this event'], self::lines($r['teams'][0]));
        $this->assertSame(['missing: "Mock Trial": "Will not participate" is stored, but Ben has this event'], self::lines($r['teams'][1]));
        $this->assertSame([], self::lines($r['teams'][2]), 'not shown');
        $this->assertSame([], self::lines($r['teams'][3]), 'not submitted');
        $this->assertSame([], self::lines($r['teams'][4]), 'no student in Mock; Quiz is optional');
        $this->assertSame(['missing'], array_column($r['teams'][0]['cells']['f11']['flags'], 'type'));
        $this->assertSame(['teams' => 5, 'submitted' => 4, 'not_submitted' => 1, 'missing' => 2, 'conflict' => 0, 'conflict_accepted' => 0, 'pair_rule' => 0, 'passing' => 0], $r['totals']);
        $this->assertSame(['missing' => 1, 'conflict' => 0, 'conflict_accepted' => 0, 'pair_rule' => 0, 'passing' => 0], $r['teams'][0]['flags']);
    }

    public function testConflictsAreFlaggedOnBothCellsAcceptedWhenAQuestionAllowsThemAndBlockEventsClashToo(): void
    {
        $students = [['name' => 'Ann', 'events' => ['Oral Argument', 'Written Advocacy', 'Spelling']], ['name' => 'Ben', 'events' => ['Oral Argument', 'Mock Trial']]];
        $build = fn (array $fields) => ScheduleReport::build($fields, self::BLOCKS, 'single_select',
            [self::team([10 => 'Mon 09:00:selected', 11 => 'Mon 09:00:selected'], ['students' => $students])])['teams'][0];

        $row = $build(self::fields());
        $this->assertSame([
            'conflict: "Oral Argument" at Mon 09:00 overlaps "Mock Trial" at Mon 09:00 for Ben',
            'conflict: "Oral Argument" at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for Ann',
            'conflict: "Oral Argument" at Mon 09:00 overlaps the block event Spelling at Mon 09:10 for Ann',
            'conflict: The block event Written Advocacy (WA) at Mon 09:00 overlaps the block event Spelling at Mon 09:10 for Ann',
        ], self::lines($row));
        $this->assertSame([3, 1, 0, 2, 2], array_map(fn ($c) => count($c['flags']), array_values($row['cells'])));

        // Oral allows conflicts: its overlaps are accepted (with Mock too: either question); two block events never are
        $row = $build(self::fields([10 => ['allow' => true]]));
        $this->assertSame(['conflict' => 1, 'conflict_accepted' => 3], array_intersect_key($row['flags'], ['conflict' => 0, 'conflict_accepted' => 0]));
        $this->assertStringEndsWith('for Ben (allowed)', $row['cells']['f11']['flags'][0]['text']);
        $this->assertSame('conflict', $row['cells']['b1']['flags'][1]['type']);
    }

    public function testPassingTimeIsTheLargerOfTheTwoAndOnlyForAStudentInBoth(): void
    {
        $lines = fn (array $answers, array $fields = []) => self::lines(ScheduleReport::build(self::fields($fields), [], 'single_select', [self::team($answers)])['teams'][0]);
        // Oral 09:00-09:15, Mock at 09:20: 5 min apart, Mock's 10 min passing time applies
        $this->assertSame(['passing: "Oral Argument" at Mon 09:00 and "Mock Trial" at Mon 09:20 are 5 min apart for Ben; passing time needs 10 min'],
            $lines([10 => 'Mon 09:00:selected', 11 => 'Mon 09:20:selected']));
        $this->assertSame([], $lines([10 => 'Mon 09:00:selected', 11 => 'Mon 09:25:selected']), '10 min apart');
        $this->assertSame([], $lines([10 => 'Mon 09:00:selected', 11 => 'Mon 09:15:selected'], [10 => ['passingTime' => 0], 11 => ['passingTime' => 0]]), 'touching, no passing time');
        $this->assertSame([], $lines([10 => 'Mon 09:00:selected', 11 => 'Mon 11:00:selected', 12 => 'Mon 09:15:selected']), 'no student in both');
    }

    public function testAvailabilityAnswersAreTextAndOnlyCheckedForOverlapsWithBlockEvents(): void
    {
        // 09:22 is 2 min after Ann's block event (Oral's passing time is 5): marks get no passing time
        $team = self::team([10 => 'Mon 09:00:preferred | Mon 09:22:if_needed | Mon 10:00:not_available', 11 => 'Mon 09:20:available']);
        $row = ScheduleReport::build(self::fields(), self::BLOCKS, 'availability', [$team])['teams'][0];
        $this->assertSame('Mon 09:00 Preferred, Mon 09:22 If needed', $row['cells']['f10']['text']);
        $this->assertSame('Mon 09:20 Available', $row['cells']['f11']['text']);
        // 09:00 overlaps Ann's block event; Oral/Mock marks are not placements, and marks get no passing time
        $this->assertSame(['conflict: "Oral Argument" at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for Ann'], self::lines($row));
        $this->assertSame('', ScheduleReport::availabilityText('Mon 09:00:not_available'));
    }

    public function testStudentRowsShowEachStudentsTimesAndTheirOwnClashes(): void
    {
        $r = ScheduleReport::build(self::fields(), self::BLOCKS, 'single_select', [
            self::team([10 => 'Mon 09:10:selected'], ['students' => [['name' => 'Ann', 'events' => ['Oral Argument', 'Written Advocacy']], ['name' => 'Ben', 'events' => ['Mock Trial', 'Spelling']]]]),
            self::team([], ['number' => '4', 'entryId' => null, 'students' => [['name' => 'Cy', 'events' => ['Mock Trial', 'Written Advocacy']]]]),
        ]);
        $this->assertSame([
            ['Ann', ['f10' => 'Mon 09:10', 'f11' => '', 'f12' => '', 'b0' => 'Mon 09:00', 'b1' => ''],
                ['"Oral Argument" at Mon 09:10 overlaps the block event Written Advocacy (WA) at Mon 09:00 for Ann']],
            ['Ben', ['f10' => '', 'f11' => 'No time picked', 'f12' => '', 'b0' => '', 'b1' => 'Mon 09:10'], []],
            ['Cy', ['f10' => '', 'f11' => 'Not submitted', 'f12' => '', 'b0' => 'Not scheduled', 'b1' => ''], []],
        ], array_map(fn ($s) => [$s['name'], $s['cells'], $s['lines']], $r['students']));
    }

    public function testCsvRowsPerTeamAndPerStudent(): void
    {
        $r = ScheduleReport::build(self::fields(), self::BLOCKS, 'single_select', [
            self::team([10 => 'Mon 09:30:selected', 11 => 'Mon 10:00:selected'], ['label' => 'Owls']),
            self::team([], ['number' => '2', 'label' => 'Hawks', 'entryId' => null, 'students' => []]),
        ]);
        $this->assertSame([
            ['Team number', 'Team name', 'Self-schedule', 'Oral Argument', 'Mock Trial', 'Quiz', 'Written Advocacy (block event)', 'Spelling (block event)', 'Flags'],
            ['1', 'Owls', 'Submitted', 'Mon 09:30', 'Mon 10:00', '', 'Mon 09:00', 'Mon 09:10', ''],
            ['2', 'Hawks', 'Not submitted', '', '', '', 'Mon 10:00', '', ''],
        ], ScheduleReport::teamsCsv($r, 'Team name'));
        $this->assertSame([
            ['Team number', 'Student', 'Oral Argument', 'Mock Trial', 'Quiz', 'Written Advocacy (block event)', 'Spelling (block event)', 'Flags'],
            ['1', 'Ann', 'Mon 09:30', '', '', 'Mon 09:00', '', ''],
            ['1', 'Ben', 'Mon 09:30', 'Mon 10:00', '', '', '', ''],
        ], ScheduleReport::studentsCsv($r, null));

        $r = ScheduleReport::build(self::fields(), [], 'single_select', [self::team([10 => 'Mon 09:00:selected', 11 => 'Mon 09:00:selected'])]);
        $this->assertSame('"Oral Argument" at Mon 09:00 overlaps "Mock Trial" at Mon 09:00 for Ben', ScheduleReport::teamsCsv($r, null)[1][5]);
        $this->assertSame(['"Oral Argument" at Mon 09:00 overlaps "Mock Trial" at Mon 09:00 for Ben'], [ScheduleReport::studentsCsv($r, null)[2][5]]);
        $this->assertSame('', ScheduleReport::studentsCsv($r, null)[1][5], 'Ann is not in Mock Trial');
    }

    /** clashes() and the server's find() agree on overlaps that involve a pick (random teams and picks). */
    public function testClashesAgreesWithTheServerChecksOverlaps(): void
    {
        mt_srand(7);
        $events = ['Oral Argument', 'Mock Trial', 'Quiz Bowl', 'Written Advocacy', 'Spelling'];
        for ($n = 0; $n < 300; $n++) {
            $fields = self::fields([10 => ['allow' => (bool) mt_rand(0, 1)], 11 => ['allow' => (bool) mt_rand(0, 1)], 12 => ['allow' => (bool) mt_rand(0, 1)]]);
            $students = [];
            for ($s = mt_rand(1, 4); $s > 0; $s--) {
                $students[] = ['name' => 'S' . $s, 'events' => array_values(array_filter($events, fn () => mt_rand(0, 1)))];
            }
            $picks = [];
            foreach (array_keys($fields) as $id) {
                if (mt_rand(0, 3)) {
                    $picks[$id] = ['Mon ' . sprintf('%02d:%02d', mt_rand(9, 10), 5 * mt_rand(0, 11))];
                }
            }
            $blocks = [['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'startTime' => 'Mon 09:' . sprintf('%02d', 5 * mt_rand(0, 11)), 'length' => 20, 'passingTime' => 5],
                ['fullName' => 'Spelling', 'abbreviation' => '', 'startTime' => 'Mon 10:00', 'length' => 10, 'passingTime' => 0]];
            $single = (bool) mt_rand(0, 1);

            $key = fn ($field, $slot, $with, $who, $allowed) => json_encode([$field, $slot, $with, $who, $allowed]);
            $found = array_map(fn ($c) => $key($c['field'], $c['slot'], $c['with']['kind'] === 'pick' ? [$c['with']['field'], $c['with']['slot']] : $c['with']['startTime'], $c['students'], $c['allowed']),
                ScheduleConflicts::find($fields, $picks, $students, $blocks, $single));
            $clashes = [];
            foreach (ScheduleConflicts::clashes($fields, $picks, $students, $blocks, $single) as $c) {
                if ($c['gap'] < 0 && $c['a']['kind'] === 'pick') {
                    $clashes[] = $key($c['a']['field'], $c['a']['slot'], $c['b']['kind'] === 'pick' ? [$c['b']['field'], $c['b']['slot']] : $c['b']['startTime'], $c['students'], $c['allowed']);
                }
                $this->assertTrue($c['gap'] >= 0 || $c['a']['kind'] === 'pick' || $c['b']['kind'] === 'block', 'a pick comes first');
            }
            sort($found);
            sort($clashes);
            $this->assertSame($found, $clashes, "instance $n");
        }
    }
}
