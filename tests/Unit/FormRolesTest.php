<?php

use Joomla\Component\Regforms\Administrator\Service\FormRoles;
use PHPUnit\Framework\TestCase;

/** N51: a form's role is derived from its stored shape; any other shape keeps its plain type. */
class FormRolesTest extends TestCase
{
    private static function form(int $id, ?int $parent, string $type, ?string $schedule = null): object
    {
        return (object) ['id' => $id, 'parent_form_id' => $parent, 'relationship_type' => $type, 'schedule_config' => $schedule];
    }

    public function testRolesOfTheTournamentShapes(): void
    {
        $roles = FormRoles::of([
            self::form(1, null, 'division'),
            self::form(2, 1, 'sub_form'),
            self::form(3, 2, 'linked'),
            self::form(4, 1, 'linked', '{"variant":"single_select"}'),
            self::form(5, 1, 'linked'),
            self::form(6, 2, 'sub_form'),
            self::form(7, 5, 'linked'),
            self::form(8, 3, 'linked', '{}'),
        ]);
        $this->assertSame([1 => 'division', 2 => 'students', 3 => 'family', 4 => 'self_scheduling', 5 => 'linked', 6 => 'sub_form', 7 => 'linked', 8 => 'linked'], $roles);
    }

    public function testACycleOrAMissingParentStillGivesEveryFormARole(): void
    {
        $roles = FormRoles::of([self::form(1, 2, 'sub_form'), self::form(2, 1, 'linked'), self::form(3, 99, 'sub_form')]);
        $this->assertSame([1, 2, 3], array_keys($roles));
        $this->assertSame('sub_form', $roles[3]);
    }

    public function testPresetsUnderEachRole(): void
    {
        $this->assertSame(['students', 'self_scheduling'], array_keys(FormRoles::presetsUnder('division')));
        $this->assertSame(['family'], array_keys(FormRoles::presetsUnder('students')));
        $this->assertSame([], FormRoles::presetsUnder('family'));
    }

    public function testHasSchedule(): void
    {
        foreach ([null, '', ' ', '{}', 'null', '[]', []] as $empty) {
            $this->assertFalse(FormRoles::hasSchedule($empty), json_encode($empty));
        }
        $this->assertTrue(FormRoles::hasSchedule('{"fieldRefs":{}}'));
        $this->assertTrue(FormRoles::hasSchedule(['variant' => 'single_select']));
    }
}
