<?php

use Joomla\Component\Regforms\Administrator\Service\SubmissionOverview;
use PHPUnit\Framework\TestCase;

/** The Submissions page's expected teams, per-linked-form columns and stats (plan Phase 7, U3/U4/U6). */
class SubmissionOverviewTest extends TestCase
{
    /**
     * Team (1, root) → Student (2, sub-form) → Permission (3, linked); Team → Schedule (4, linked);
     * Schedule → Confirm (5, linked of a linked form). Volunteer (6) is a second root form.
     */
    private static function forms(): array
    {
        return [
            1 => ['parent' => 0, 'type' => 'division', 'title' => 'Team'],
            2 => ['parent' => 1, 'type' => 'sub_form', 'title' => 'Student'],
            3 => ['parent' => 2, 'type' => 'linked', 'title' => 'Permission'],
            4 => ['parent' => 1, 'type' => 'linked', 'title' => 'Schedule'],
            5 => ['parent' => 4, 'type' => 'linked', 'title' => 'Confirm'],
            6 => ['parent' => 0, 'type' => 'division', 'title' => 'Volunteer'],
        ];
    }

    /** id => [form, parent, test] */
    private static function overview(array $entries): SubmissionOverview
    {
        $rows = [];
        foreach ($entries as $id => [$form, $parent, $test]) {
            $rows[$id] = ['form' => $form, 'parent' => $parent, 'test' => $test];
        }

        return new SubmissionOverview(self::forms(), $rows);
    }

    public function testLinkedFormsInTreeOrderWithSingleFlag(): void
    {
        $o = self::overview([]);
        $this->assertSame([
            ['id' => 3, 'title' => 'Permission', 'single' => false],
            ['id' => 4, 'title' => 'Schedule', 'single' => true],
            ['id' => 5, 'title' => 'Confirm', 'single' => true],
        ], $o->linkedForms(1));
        $this->assertSame([['id' => 3, 'title' => 'Permission', 'single' => true]], $o->linkedForms(2));
        $this->assertSame([], $o->linkedForms(6));
    }

    public function testLinkedCountsPerEntry(): void
    {
        $o = self::overview([
            10 => [1, 0, false],                       // team A
            11 => [2, 10, false], 12 => [2, 10, false], 13 => [2, 10, false],
            21 => [3, 11, false], 22 => [3, 12, false], // two of three permissions
            30 => [4, 10, false],                       // schedule, no confirm yet
            40 => [1, 0, false],                        // team B: nothing below
        ]);
        $this->assertSame([3 => ['done' => 2, 'expected' => 3], 4 => ['done' => 1, 'expected' => 1], 5 => ['done' => 0, 'expected' => 1]],
            $o->linkedCounts(10));
        $this->assertSame([3 => ['done' => 0, 'expected' => 0], 4 => ['done' => 0, 'expected' => 1], 5 => ['done' => 0, 'expected' => 0]],
            $o->linkedCounts(40));
        // A sub-form entry counts its own linked forms
        $this->assertSame([3 => ['done' => 1, 'expected' => 1]], $o->linkedCounts(11));
        $this->assertSame([3 => ['done' => 0, 'expected' => 1]], $o->linkedCounts(13));
    }

    public function testSubFormCountIsDirectSubFormEntries(): void
    {
        $o = self::overview([10 => [1, 0, false], 11 => [2, 10, false], 12 => [2, 10, true], 30 => [4, 10, false], 21 => [3, 11, false]]);
        $this->assertSame(2, $o->subFormCount(10));
        $this->assertSame(0, $o->subFormCount(11));
    }

    public function testTwoLinkedEntriesUnderOneParentCountOnce(): void
    {
        $o = self::overview([10 => [1, 0, false], 30 => [4, 10, false], 31 => [4, 10, false]]);
        $this->assertSame(['done' => 1, 'expected' => 1], $o->linkedCounts(10)[4]);
    }

    public function testTestEntriesLeftOutWhenNotCounted(): void
    {
        $o = self::overview([
            10 => [1, 0, false], 11 => [2, 10, false], 12 => [2, 10, true], 21 => [3, 12, true],
        ]);
        $this->assertSame(['done' => 1, 'expected' => 2], $o->linkedCounts(10)[3]);
        $this->assertSame(['done' => 0, 'expected' => 1], $o->linkedCounts(10, false)[3]);
    }

    public function testTeamRowsOrderAndStatus(): void
    {
        $rows = SubmissionOverview::teamRows(['Alpha', 'Beta', 'Gamma', 'Delta'], [
            // entry id => [answer, counted]; given newest first, as the page loads them
            50 => ['Zeta', true],    // not on the list
            51 => ['', true],        // unanswered: not on the list
            52 => ['Gamma', true],
            53 => ['Alpha', true],   // Alpha twice: duplicate
            54 => ['Alpha', true],
            55 => ['Beta', false],   // a test entry in an open tournament registers nothing
        ]);
        $this->assertSame([
            ['entry' => 53, 'team' => 'Alpha', 'status' => 'duplicate'],
            ['entry' => 54, 'team' => 'Alpha', 'status' => 'duplicate'],
            ['entry' => null, 'team' => 'Beta', 'status' => 'not_registered'],
            ['entry' => 55, 'team' => 'Beta', 'status' => 'test'],
            ['entry' => 52, 'team' => 'Gamma', 'status' => 'registered'],
            ['entry' => null, 'team' => 'Delta', 'status' => 'not_registered'],
            ['entry' => 50, 'team' => 'Zeta', 'status' => 'not_on_list'],
            ['entry' => 51, 'team' => '', 'status' => 'not_on_list'],
        ], $rows);
    }

    public function testOptionsCompareExactly(): void
    {
        // Stored answers are the option text (the form validates them exactly): "12" is not "012"
        $rows = SubmissionOverview::teamRows(['12'], [7 => ['012', true]]);
        $this->assertSame(['not_registered', 'not_on_list'], array_column($rows, 'status'));
    }

    public function testRepeatedOptionIsOneTeam(): void
    {
        $rows = SubmissionOverview::teamRows(['A', 'A', 'B'], [7 => ['A', true]]);
        $this->assertSame([['entry' => 7, 'team' => 'A', 'status' => 'registered'], ['entry' => null, 'team' => 'B', 'status' => 'not_registered']], $rows);
    }

    public function testStats(): void
    {
        $o = self::overview([
            10 => [1, 0, false], 11 => [2, 10, false], 12 => [2, 10, false], 21 => [3, 11, false], 22 => [3, 12, false], 30 => [4, 10, false],
            40 => [1, 0, false], 41 => [2, 40, false], 42 => [2, 40, false], 51 => [3, 41, false],
            60 => [1, 0, false],                               // no students, no schedule
            70 => [1, 0, true], 71 => [4, 70, true],           // a test team: left out when not counted
        ]);
        $teamRows = SubmissionOverview::teamRows(['A', 'B', 'C', 'D', 'E'], [
            70 => ['E', false], 60 => ['C', true], 40 => ['B', true], 10 => ['A', true],
        ]);
        $stats = $o->stats(1, false, $teamRows);
        $this->assertSame(['expected' => 5, 'registered' => 3, 'duplicates' => 0, 'notOnList' => 0], $stats['teams']);
        $this->assertSame(3, $stats['entries']);
        $this->assertSame([
            // Permission: 3 of 4 students; teams with students: A complete, B not; C has none
            ['id' => 3, 'title' => 'Permission', 'single' => false, 'done' => 3, 'expected' => 4, 'complete' => 1, 'withExpected' => 2],
            ['id' => 4, 'title' => 'Schedule', 'single' => true, 'done' => 1, 'expected' => 3, 'complete' => 1, 'withExpected' => 3],
            ['id' => 5, 'title' => 'Confirm', 'single' => true, 'done' => 0, 'expected' => 1, 'complete' => 0, 'withExpected' => 1],
        ], $stats['linked']);

        // In a draft the test team counts
        $draft = $o->stats(1, true, null);
        $this->assertNull($draft['teams']);
        $this->assertSame(4, $draft['entries']);
        $this->assertSame(['done' => 2, 'expected' => 4, 'complete' => 2, 'withExpected' => 4], array_intersect_key($draft['linked'][1], array_flip(['done', 'expected', 'complete', 'withExpected'])));
    }

    public function testStatsOnlyForTheRootFormAsked(): void
    {
        $o = self::overview([10 => [1, 0, false], 80 => [6, 0, false], 81 => [6, 0, false]]);
        $this->assertSame(1, $o->stats(1, false, null)['entries']);
        $this->assertSame(2, $o->stats(6, false, null)['entries']);
    }

    /** Reminders (U8): parent entries without the linked entry, with their root; test entries per countTests */
    public function testMissingLinkedEntriesWithTheirRoot(): void
    {
        $o = self::overview([
            10 => [1, 0, false],
            11 => [2, 10, false], 12 => [2, 10, false],
            21 => [3, 11, false],                 // 11 has its permission, 12 not
            30 => [4, 10, false],                 // team 10's schedule, no confirm
            40 => [1, 0, true],                   // a test team
            41 => [2, 40, false],                 // ... its student (not a test entry itself)
            50 => [1, 0, false],                  // team without schedule
            60 => [6, 0, false],                  // volunteer
        ]);
        $this->assertSame([12 => 10, 41 => 40], $o->missing(3, true));
        $this->assertSame([12 => 10], $o->missing(3, false), 'an entry beneath a test entry counts as a test');
        $this->assertSame([40 => 40, 50 => 50], $o->missing(4, true));
        $this->assertSame([30 => 10], $o->missing(5, true), 'a linked form of a linked form');
        $this->assertSame([], $o->missing(2, true), 'not a linked form');
        $this->assertSame([], $o->missing(99, true), 'unknown form');
        $this->assertSame([10, false], $o->divisionEntryOf(21));
        $this->assertSame([40, true], $o->divisionEntryOf(41));
        $this->assertSame([60, false], $o->divisionEntryOf(60));
    }
}
