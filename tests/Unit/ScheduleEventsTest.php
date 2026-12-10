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
        $this->assertSame('Full Event Name: "rocks" is not a choice of the Student Events Field "Events". Choose one of its choices.',
            ScheduleEvents::nameError('rocks', self::OPTIONS, 'Events', 'Full Event Name'), 'case matters, as in the schedule');
        $this->assertSame('Block event 2 (R): choose its event.', ScheduleEvents::nameError('  ', self::OPTIONS, 'Events', 'Block event 2 (R)'));
        $this->assertSame("Full Event Name: set the Student Events Field in the form's schedule configuration first.",
            ScheduleEvents::nameError('Rocks', null, '', 'Full Event Name'));
        $this->assertSame('Full Event Name: the Student Events Field "Notes" has no choices.', ScheduleEvents::nameError('Rocks', [], 'Notes', 'Full Event Name'));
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
            'Block event 2 (RH): "Rock Hound" is not a choice of the Student Events Field "Events". Choose one of its choices.',
            'Block event 3: choose its event.',
        ], ScheduleEvents::blockEventErrors($events, self::OPTIONS, 'Events'));
        $this->assertSame([], ScheduleEvents::blockEventErrors([], null, ''), 'no block events, no ref needed');
    }
}
