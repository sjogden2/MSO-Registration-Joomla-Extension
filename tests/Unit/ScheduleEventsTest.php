<?php

use Joomla\Component\Regforms\Administrator\Service\ScheduleEvents;
use PHPUnit\Framework\TestCase;

/** Schedule event names are choices of the Student Events Field (admin/src/Service/ScheduleEvents.php; plan Phase 4, N9). */
class ScheduleEventsTest extends TestCase
{
    private const OPTIONS = ['Oral Argument', 'Written Advocacy', 'Rocks'];

    public function testAChoiceIsAccepted(): void
    {
        $this->assertNull(ScheduleEvents::nameError('Rocks', self::OPTIONS, 'Events', 'Full Event Name'));
        $this->assertNull(ScheduleEvents::nameError(' Rocks ', [' Rocks'], 'Events', 'Full Event Name'), 'compared trimmed, as answers are split');
    }

    public function testEverythingElseIsAnError(): void
    {
        $this->assertSame('Full Event Name: “rocks” is not a choice of the Student Events Field “Events”. Choose one of its choices.',
            ScheduleEvents::nameError('rocks', self::OPTIONS, 'Events', 'Full Event Name'), 'case matters, as in the schedule');
        $this->assertSame('Block event 2 (R): choose its event.', ScheduleEvents::nameError('  ', self::OPTIONS, 'Events', 'Block event 2 (R)'));
        $this->assertSame("Full Event Name: set the Student Events Field in the form's schedule configuration first.",
            ScheduleEvents::nameError('Rocks', null, '', 'Full Event Name'));
        $this->assertSame('Full Event Name: the Student Events Field “Notes” has no choices. Add its choices first.', ScheduleEvents::nameError('Rocks', [], 'Notes', 'Full Event Name'));
    }

    /** #88: passing time is minutes between a student's events, never negative; the editors use the same wording. */
    public function testANegativePassingTimeIsRefused(): void
    {
        foreach ([0, 10, '15', null, ''] as $ok) {
            $this->assertNull(ScheduleEvents::passingTimeError($ok, 'Passing Time'), json_encode($ok));
        }
        $this->assertSame('Passing Time: the passing time cannot be negative (-5). Enter 0 or more minutes.', ScheduleEvents::passingTimeError(-5, 'Passing Time'));
        $this->assertSame('Passing Time: the passing time cannot be negative (-10). Enter 0 or more minutes.', ScheduleEvents::passingTimeError('-10', 'Passing Time'));
        $this->assertSame(['Block event 2 (R): the passing time cannot be negative (-1). Enter 0 or more minutes.'], ScheduleEvents::blockEventPassingErrors([
            ['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'passingTime' => 10],
            ['fullName' => 'Rocks', 'abbreviation' => 'R', 'passingTime' => -1],
            ['fullName' => 'Oral Argument'],
        ]));
    }

    public function testBlockEventErrorsNameEachEvent(): void
    {
        $events = [
            ['fullName' => 'Rocks', 'abbreviation' => 'R'],
            ['fullName' => 'Rock Hound', 'abbreviation' => 'RH'],
            ['fullName' => '', 'abbreviation' => ''],
            'junk',
        ];
        $this->assertSame([
            'Block event 2 (RH): “Rock Hound” is not a choice of the Student Events Field “Events”. Choose one of its choices.',
            'Block event 3: choose its event.',
        ], ScheduleEvents::blockEventErrors($events, self::OPTIONS, 'Events'));
        $this->assertSame([], ScheduleEvents::blockEventErrors([], null, ''), 'no block events, no ref needed');
    }
}
