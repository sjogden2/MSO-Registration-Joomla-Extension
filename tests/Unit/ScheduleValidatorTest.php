<?php

use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\TestCase;

class ScheduleValidatorTest extends TestCase
{
    public function testTallyStripsStateSuffix(): void
    {
        $counts = ScheduleValidator::tallySlotValues([
            'Mon 09:00:selected',
            'Mon 09:00:selected',
            'Mon 09:20:preferred | Mon 09:40:if_needed',
            '09:00',
            '',
        ]);
        $this->assertSame(2, $counts['Mon 09:00']);
        $this->assertSame(1, $counts['Mon 09:20']);
        $this->assertSame(1, $counts['Mon 09:40']);
        $this->assertSame(1, $counts['09:00']);
    }

    private function validator(array $usage): ScheduleValidator
    {
        return new class ($this->createMock(DatabaseInterface::class), $usage) extends ScheduleValidator {
            public function __construct(DatabaseInterface $db, private array $usage)
            {
                parent::__construct($db);
            }

            public function getScheduleSlotUsageCounts(int $fieldId, ?int $excludeSubmissionId = null): array
            {
                return $this->usage;
            }
        };
    }

    private function field(array $timeslots): array
    {
        return [5 => (object) [
            'id' => 5, 'field_type' => 'SCHEDULE', 'label' => 'Oral Argument',
            'config' => ['timeslots' => $timeslots],
        ]];
    }

    private function formDef(string $variant): object
    {
        return (object) ['id' => 1, 'schedule_config' => json_encode(['variant' => $variant])];
    }

    public function testSingleSelectCapacityEnforced(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/capacity/');
        $this->validator(['Mon 09:00' => 1])->validateScheduleSelection(
            [5 => 'Mon 09:00:selected'],
            $this->formDef('single_select'),
            $this->field([['day' => 'Mon', 'startTime' => '09:00', 'capacity' => 1]]),
            null
        );
    }

    public function testSingleSelectZeroCapacityIsUnlimited(): void
    {
        $this->validator(['Mon 09:00' => 50])->validateScheduleSelection(
            [5 => 'Mon 09:00:selected'],
            $this->formDef('single_select'),
            $this->field([['day' => 'Mon', 'startTime' => '09:00', 'capacity' => 0]]),
            null
        );
        $this->addToAssertionCount(1);
    }

    public function testSingleSelectRejectsMultipleSlots(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator([])->validateScheduleSelection(
            [5 => 'Mon 09:00:selected | Mon 09:20:selected'],
            $this->formDef('single_select'),
            $this->field([['day' => 'Mon', 'startTime' => '09:00'], ['day' => 'Mon', 'startTime' => '09:20']]),
            null
        );
    }

    public function testAvailabilityIgnoresCapacity(): void
    {
        $this->validator(['Mon 09:00' => 99])->validateScheduleSelection(
            [5 => 'Mon 09:00:preferred | Mon 09:20:not_available'],
            $this->formDef('availability'),
            $this->field([['day' => 'Mon', 'startTime' => '09:00', 'capacity' => 1], ['day' => 'Mon', 'startTime' => '09:20', 'capacity' => 1]]),
            null
        );
        $this->addToAssertionCount(1);
    }

    public function testAvailabilityRejectsUnknownState(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator([])->validateScheduleSelection(
            [5 => 'Mon 09:00:selected'],
            $this->formDef('availability'),
            $this->field([['day' => 'Mon', 'startTime' => '09:00']]),
            null
        );
    }

    public function testUnknownSlotRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/is not one of its timeslots/');
        $this->validator([])->validateScheduleSelection(
            [5 => 'Tue 10:00:selected'],
            $this->formDef('single_select'),
            $this->field([['day' => 'Mon', 'startTime' => '09:00']]),
            null
        );
    }

    public function testHeldSlotNotRecheckedOnEdit(): void
    {
        // Slot overfilled (e.g. legacy data); the edited submission already holds it
        $this->validator(['Mon 09:00' => 3])->validateScheduleSelection(
            [5 => 'Mon 09:00:selected'],
            $this->formDef('single_select'),
            $this->field([['day' => 'Mon', 'startTime' => '09:00', 'capacity' => 1]]),
            7,
            [5 => 'Mon 09:00:selected']
        );
        $this->addToAssertionCount(1);
    }

    public function testNotParticipatingAccepted(): void
    {
        $this->validator([])->validateScheduleSelection(
            [5 => 'Will not participate'],
            $this->formDef('single_select'),
            $this->field([['day' => 'Mon', 'startTime' => '09:00']]),
            null
        );
        $this->addToAssertionCount(1);
    }
}
