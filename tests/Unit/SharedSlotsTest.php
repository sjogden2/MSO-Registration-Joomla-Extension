<?php

namespace Joomla\Component\Regforms\Tests;

use Joomla\Component\Regforms\Site\Service\SharedSlots;
use PHPUnit\Framework\TestCase;

/** Shared timeslots (plan Phase 13c, N42): the list, the save check, the writes of a save, remapping, the import check. */
final class SharedSlotsTest extends TestCase
{
    /**
     * Two root forms (B, C) with a self-schedule form each (single selection), a third root form (D) whose schedule form
     * marks availability; B's schedule form has two questions, C's one, D's one.
     */
    private function forms(): array
    {
        return [
            1 => SharedSlots::formRow('Division B', 0, 'division', null),
            2 => SharedSlots::formRow('B Schedule', 1, 'linked', ['variant' => 'single_select']),
            3 => SharedSlots::formRow('Division C', 0, 'division', null),
            4 => SharedSlots::formRow('C Schedule', 3, 'linked', '{"fieldRefs":{}}'),
            5 => SharedSlots::formRow('Division D', 0, 'division', null),
            6 => SharedSlots::formRow('D Schedule', 5, 'linked', ['variant' => 'availability']),
            7 => SharedSlots::formRow('C Extra Schedule', 3, 'linked', ['variant' => 'single_select']),
        ];
    }

    private function slots(array $times, int $cap = 2, int $length = 30): array
    {
        return ['fullName' => 'Boomilever', 'length' => $length,
            'timeslots' => array_map(fn ($t) => ['day' => '', 'startTime' => $t, 'capacity' => $cap], $times)];
    }

    private function fields(array $configs = []): array
    {
        $f = fn (int $form, string $label) => ['form' => $form, 'label' => $label, 'type' => 'SCHEDULE', 'config' => $this->slots(['09:00', '09:30'])];
        $fields = [10 => $f(2, 'Boomilever'), 11 => $f(2, 'Bridge'), 20 => $f(4, 'Boomilever'), 30 => $f(6, 'Boomilever'), 40 => $f(7, 'Boomilever')];
        foreach ($configs as $id => $config) {
            $fields[$id]['config'] = $config + $fields[$id]['config'];
        }

        return $fields;
    }

    public function testTheListIsReadNormalisedAndTheGroupStartsWithTheQuestion(): void
    {
        $this->assertSame([20, 5], SharedSlots::of(['sharedWith' => ['20', 20, 'x', 0, -1, 5]]));
        $this->assertSame([], SharedSlots::of(['sharedWith' => 'x']));
        $this->assertSame([], SharedSlots::of(null));
        $this->assertSame([20], SharedSlots::of('{"sharedWith":[20]}'));
        $this->assertSame([10, 20, 30], SharedSlots::group(10, ['sharedWith' => [20, 10, 30]]));
        $this->assertSame([10], SharedSlots::group(10, []));
    }

    /**
     * The forms the Schedule Solver solves together (step 2): linked through any question, transitively, in form order;
     * a form sharing nothing is alone; a listed question of a form without single selection does not join it.
     */
    public function testTheFormsSolvedTogether(): void
    {
        $forms = $this->forms();
        $this->assertSame([2], SharedSlots::run(2, $this->fields(), $forms));
        // B's Bridge with C Extra's Boomilever, C's Boomilever with B's: B, C and C Extra (via B) in form order
        $fields = $this->fields([10 => ['sharedWith' => [20]], 20 => ['sharedWith' => [10]], 11 => ['sharedWith' => [40]], 40 => ['sharedWith' => [11]]]);
        $this->assertSame([2, 4, 7], SharedSlots::run(4, $fields, $forms));
        $this->assertSame([2, 4, 7], SharedSlots::run(7, $fields, $forms));
        // A stale list naming D's question (availability) or a question that is gone joins nothing
        $fields = $this->fields([10 => ['sharedWith' => [30, 99]]]);
        $this->assertSame([2], SharedSlots::run(2, $fields, $forms));
    }

    public function testFormRowsAndRoots(): void
    {
        $forms = $this->forms();
        $this->assertTrue($forms[4]['single'], 'no variant = single selection');
        $this->assertFalse($forms[6]['single'], 'availability');
        $this->assertFalse($forms[1]['single'], 'no schedule configuration');
        $this->assertFalse(SharedSlots::formRow('x', 0, 'division', '{}')['single'], 'an empty configuration');
        $this->assertSame(3, SharedSlots::division(7, $forms));
        $this->assertSame(1, SharedSlots::division(1, $forms));
        $this->assertSame(0, SharedSlots::division(99, $forms));
    }

    public function testTheSaveCheckRefusesEachRuleWithItsWords(): void
    {
        $forms = $this->forms();
        $fields = $this->fields();
        $this->assertSame([], SharedSlots::problems(10, 2, [20], $fields, $forms));
        $this->assertSame([], SharedSlots::problems(10, 2, [], $fields, $forms), 'no list, nothing to check');
        $this->assertSame([], SharedSlots::problems(0, 2, [20], $fields, $forms), 'a new question');
        $this->assertSame([], SharedSlots::problems(10, 2, [10, 20], $fields, $forms), 'itself is ignored');

        $this->assertSame(['Shared timeslots: question 99 is not a schedule question of this tournament. Remove it from the list.'],
            SharedSlots::problems(10, 2, [99], $fields, $forms));
        $this->assertSame(['Shared timeslots: “D Schedule — Boomilever” is on a form without a schedule configuration with Single Timeslot Selection.'],
            SharedSlots::problems(10, 2, [30], $fields, $forms));
        $this->assertSame(['Shared timeslots: “D Schedule” has no schedule configuration with Single Timeslot Selection, so its questions cannot share timeslots.'],
            SharedSlots::problems(30, 6, [20], $fields, $forms));
        // Same form, or another form under the same root form
        $this->assertSame(['Shared timeslots: “B Schedule — Bridge” and “B Schedule — Boomilever” are in the same division “Division B”. Each division can share one question.'],
            SharedSlots::problems(10, 2, [11], $fields, $forms));
        $this->assertSame(['Shared timeslots: “C Extra Schedule — Boomilever” and “C Schedule — Boomilever” are in the same division “Division C”. Each division can share one question.'],
            SharedSlots::problems(10, 2, [20, 40], $fields, $forms));
        $this->assertSame(['Shared timeslots: “B Schedule — Bridge” and “this question” are in the same division “Division B”. Each division can share one question.'],
            SharedSlots::problems(0, 2, [11], $fields, $forms));

        // A question of another group: refused until it leaves it; the question's own group is fine
        $grouped = $this->fields([20 => ['sharedWith' => [11]], 11 => ['sharedWith' => [20]]]);
        $this->assertSame(['Shared timeslots: “C Schedule — Boomilever” already shares timeslots with “B Schedule — Bridge”. Remove it from that list first.'],
            SharedSlots::problems(10, 2, [20], $grouped, $forms));
        $this->assertSame([], SharedSlots::problems(11, 2, [20], $grouped, $forms), 'its own group');
        $three = $this->fields([10 => ['sharedWith' => [20, 40]], 20 => ['sharedWith' => [10, 40]], 40 => ['sharedWith' => [10, 20]]]);
        $this->assertSame([], SharedSlots::problems(10, 2, [20], $three, $forms), 'dropping one member of its own group');
    }

    public function testASaveWritesItsSharedPartsAndTheListsToTheMembers(): void
    {
        $fields = $this->fields([20 => ['passingTime' => 5, 'fullName' => 'Boomilever C']]);
        $own = $this->slots(['08:00', '08:30', '09:00'], 3, 40) + ['passingTime' => 10, 'sharedWith' => [20]];
        $writes = SharedSlots::plan(10, $own, $fields);
        $this->assertSame([20], array_keys($writes));
        $this->assertSame($own['timeslots'], $writes[20]['timeslots'], 'the linking question wins');
        $this->assertSame(40, $writes[20]['length']);
        $this->assertSame([10], $writes[20]['sharedWith']);
        $this->assertSame(5, $writes[20]['passingTime'], 'not shared');
        $this->assertSame('Boomilever C', $writes[20]['fullName'], 'not shared');
        // Timeslot Use goes with the timeslots: set, and taken away again (Spread leaves the key out)
        $this->assertSame('cluster', SharedSlots::plan(10, $own + ['timePreference' => 'cluster'], $fields)[20]['timePreference']);
        $clustered = $this->fields([20 => ['timePreference' => 'cluster']]);
        $this->assertArrayNotHasKey('timePreference', SharedSlots::plan(10, $own, $clustered)[20]);

        // A third question joins: both members get the whole list
        $fields = $this->fields([10 => ['sharedWith' => [20]], 20 => ['sharedWith' => [10]]]);
        $writes = SharedSlots::plan(10, array_merge($own, ['sharedWith' => [20, 40]]), $fields);
        $this->assertSame([10, 40], $writes[20]['sharedWith']);
        $this->assertSame([10, 20], $writes[40]['sharedWith']);
    }

    public function testQuestionsThatLeaveKeepTheirTimeslotsAndLoseTheList(): void
    {
        $fields = $this->fields([10 => ['sharedWith' => [20, 40]], 20 => ['sharedWith' => [10, 40]], 40 => ['sharedWith' => [10, 20]]]);
        $own = $fields[10]['config'];
        $own['sharedWith'] = [20];
        $own['timeslots'] = $this->slots(['11:00'])['timeslots'];
        $writes = SharedSlots::plan(10, $own, $fields);
        $this->assertSame([10], $writes[20]['sharedWith']);
        $this->assertSame($own['timeslots'], $writes[20]['timeslots']);
        $this->assertArrayNotHasKey('sharedWith', $writes[40], 'left the group');
        $this->assertSame($fields[40]['config']['timeslots'], $writes[40]['timeslots'], 'keeps its own copy');

        // An empty list: every member is alone
        unset($own['sharedWith']);
        $writes = SharedSlots::plan(10, $own, $fields);
        $this->assertSame([20, 40], array_keys($writes));
        $this->assertArrayNotHasKey('sharedWith', $writes[20]);
        $this->assertArrayNotHasKey('sharedWith', $writes[40]);
        $this->assertSame([], SharedSlots::plan(11, $fields[11]['config'], $fields), 'a question in no group writes nothing');
    }

    public function testComparingDeletingAndRemapping(): void
    {
        $a = $this->slots(['09:00', '09:30']);
        $this->assertTrue(SharedSlots::same($a, $a + ['passingTime' => 9, 'fullName' => 'x']));
        $this->assertTrue(SharedSlots::same($a, ['length' => '30', 'timeslots' => [['startTime' => ' 09:00', 'capacity' => '2'], ['day' => '', 'startTime' => '09:30', 'capacity' => 2]]]));
        $this->assertFalse(SharedSlots::same($a, $this->slots(['09:00', '09:30'], 3)), 'capacity');
        $this->assertFalse(SharedSlots::same($a, $this->slots(['09:00', '09:30'], 2, 20)), 'length');
        $this->assertFalse(SharedSlots::same($a, $this->slots(['09:00'])), 'a slot');
        // Timeslot Use (1.68.0) is shared too: absent and "spread" are the same
        $this->assertTrue(SharedSlots::same($a, $a + ['timePreference' => 'spread']));
        $this->assertFalse(SharedSlots::same($a, $a + ['timePreference' => 'cluster']), 'Timeslot Use');

        $this->assertSame(['sharedWith' => [30]], SharedSlots::withoutFields(['sharedWith' => [20, 30]], [20]));
        $this->assertSame(['x' => 1], SharedSlots::withoutFields(['x' => 1, 'sharedWith' => [20]], [20]));
        $this->assertSame(['x' => 1], SharedSlots::withoutFields(['x' => 1], [20]));

        $this->assertSame([['sharedWith' => [120, 140]], 1], SharedSlots::remap(['sharedWith' => [20, 30, 40]], [20 => 120, 40 => 140]));
        $this->assertSame([['x' => 1], 1], SharedSlots::remap(['x' => 1, 'sharedWith' => [20]], []));
        $this->assertSame([['x' => 1], 0], SharedSlots::remap(['x' => 1], [20 => 120]));
    }

    public function testTheImportCheckFindsOneSidedListsDifferentTimeslotsAndBrokenRules(): void
    {
        $forms = $this->forms();
        $this->assertSame([], SharedSlots::consistency($this->fields([10 => ['sharedWith' => [20]], 20 => ['sharedWith' => [10]]]), $forms));
        $this->assertSame(['Shared timeslots: “B Schedule — Boomilever” lists “C Schedule — Boomilever”, whose own list does not match.'],
            SharedSlots::consistency($this->fields([10 => ['sharedWith' => [20]]]), $forms));
        $this->assertSame(['Shared timeslots: “B Schedule — Boomilever” and “C Schedule — Boomilever” share timeslots but their timeslots, length or Timeslot Use differ.',
            'Shared timeslots: “C Schedule — Boomilever” and “B Schedule — Boomilever” share timeslots but their timeslots, length or Timeslot Use differ.'],
            SharedSlots::consistency($this->fields([10 => ['sharedWith' => [20]], 20 => ['sharedWith' => [10], 'length' => 20]]), $forms));
        $this->assertSame(['Shared timeslots: “D Schedule — Boomilever” is on a form without a schedule configuration with Single Timeslot Selection.',
            'Shared timeslots: “D Schedule” has no schedule configuration with Single Timeslot Selection, so its questions cannot share timeslots.'],
            SharedSlots::consistency($this->fields([10 => ['sharedWith' => [30]], 30 => ['sharedWith' => [10]]]), $forms));
        // Only the groups asked for
        $this->assertSame([], SharedSlots::consistency($this->fields([10 => ['sharedWith' => [20]]]), $forms, [11]));
    }
}
