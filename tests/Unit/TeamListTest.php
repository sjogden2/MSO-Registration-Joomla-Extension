<?php

use Joomla\Component\Regforms\Site\Service\TeamList;
use PHPUnit\Framework\TestCase;

/** Block-event team lists: ranges, duplicates, the save check (site/src/Service/TeamList.php; plan Phase 4, N10/N11). */
class TeamListTest extends TestCase
{
    private static function cases(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/team-list-cases.json'), true);
    }

    public function testParseCases(): void
    {
        foreach (self::cases()['parse'] as $case) {
            $got = TeamList::parse($case['in']);
            if (is_string($case['teams'])) {
                $this->assertCount((int) $case['teams'], $got['teams'], $case['in']);
            } else {
                $this->assertSame($case['teams'], $got['teams'], 'teams of "' . $case['in'] . '"');
            }
            $this->assertSame($case['errors'], $got['errors'], 'errors of "' . $case['in'] . '"');
        }
    }

    public function testKeyCases(): void
    {
        foreach (self::cases()['key'] as [$in, $key]) {
            $this->assertSame($key, TeamList::key($in), "key of \"$in\"");
        }
    }

    public function testExpandIsTheTeams(): void
    {
        $this->assertSame(['1', '2', '3', '5'], TeamList::expand('1-3, 5'));
    }

    public function testContainsComparesByKey(): void
    {
        $this->assertTrue(TeamList::contains('1-15, 22', '12'));
        $this->assertTrue(TeamList::contains('1-15, 22', '012'));
        $this->assertTrue(TeamList::contains('12-B', '12-B'));
        $this->assertFalse(TeamList::contains('1-15, 22', '16'));
        // An empty team number matches nothing, not even an empty list or a trailing comma
        $this->assertFalse(TeamList::contains('', ''));
        $this->assertFalse(TeamList::contains('101,', ''));
    }

    public function testDuplicatesAcrossSlotsAfterExpansion(): void
    {
        $slots = [
            ['startTime' => '09:00', 'teams' => '1-15'],
            ['startTime' => '09:30', 'teams' => '12, 16'],
            ['startTime' => '10:00', 'teams' => '017, 15'],
            ['day' => 'Sat', 'startTime' => '10:30', 'teams' => '17'],
        ];
        $this->assertSame([
            '12' => ['9:00', '9:30'],
            '15' => ['9:00', '10:00'],
            '17' => ['10:00', 'Sat 10:30'],
        ], TeamList::duplicatesAcrossSlots($slots));
    }

    public function testATeamListedTwiceInOneSlotIsNotADuplicate(): void
    {
        $this->assertSame([], TeamList::duplicatesAcrossSlots([['startTime' => '09:00', 'teams' => '1-15, 12']]));
    }

    public function testBlockEventErrorsNameEventTeamAndSlots(): void
    {
        $events = [
            ['fullName' => 'Oral Argument', 'timeslots' => [['startTime' => '09:00', 'teams' => '1-15'], ['startTime' => '09:30', 'teams' => '12']]],
            // Same full name, another block event (multi-phase): a team may appear once in each
            ['fullName' => 'Oral Argument', 'timeslots' => [['startTime' => '13:00', 'teams' => '12']]],
            ['fullName' => 'Rocks', 'abbreviation' => 'R', 'timeslots' => [['startTime' => '11:00', 'teams' => '5-3, 4']]],
        ];
        $this->assertSame([
            'Team 12 is in Oral Argument at 9:00 and 9:30.',
            'Rocks at 11:00: "5-3" is a range that runs backwards; write it as 3-5.',
        ], TeamList::blockEventErrors($events));
    }

    public function testBlockEventErrorsOnStoredShapes(): void
    {
        $this->assertSame([], TeamList::blockEventErrors([]));
        $this->assertSame([], TeamList::blockEventErrors([['fullName' => 'X'], ['fullName' => 'Y', 'timeslots' => [['startTime' => '9:00']]], 'junk']));
        // An event with no full name is named by its abbreviation, then by its position
        $this->assertSame(['Team 1 is in block event 1 at 9:00 and 9:30.'],
            TeamList::blockEventErrors([['timeslots' => [['startTime' => '09:00', 'teams' => '1'], ['startTime' => '09:30', 'teams' => '1']]]]));
    }

    public function testStephensDefinitionPasses(): void
    {
        $file = __DIR__ . '/../../../devenv/fixtures/elementary-macomb-2026.json';
        if (!is_file($file)) {
            $this->markTestSkipped('fixture definition not present (workspace only)');
        }
        $checked = 0;
        foreach (json_decode(file_get_contents($file), true)['form_definitions'] as $fd) {
            $config = is_string($fd['schedule_config'] ?? null) ? json_decode($fd['schedule_config'], true) : ($fd['schedule_config'] ?? null);
            if ($config) {
                $this->assertSame([], TeamList::blockEventErrors($config['blockEvents'] ?? []));
                $checked += count($config['blockEvents'] ?? []);
            }
        }
        $this->assertGreaterThan(0, $checked);
    }
}
