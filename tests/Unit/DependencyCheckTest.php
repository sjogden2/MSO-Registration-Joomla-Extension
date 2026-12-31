<?php

use Joomla\Component\Regforms\Administrator\Service\DependencyCheck;
use PHPUnit\Framework\TestCase;

/**
 * Questions that depend on other questions (admin/src/Service/DependencyCheck.php): which forms count as
 * "earlier" for Fill from, and what is wrong with a question's Fill from.
 * Design: tech_docs/design/parent-fields.md.
 */
class DependencyCheckTest extends TestCase
{
    /** Stephen's tournament: Team (root) > Student (sub-form) > Student Information (linked); Team > Self-Scheduling (linked) */
    private static function tree(): DependencyCheck
    {
        $c = new DependencyCheck();
        $c->forms = [
            1 => ['parent' => 0, 'title' => 'Team', 'relationship' => 'division'],
            2 => ['parent' => 1, 'title' => 'Student', 'relationship' => 'sub_form'],
            3 => ['parent' => 2, 'title' => 'Student Information', 'relationship' => 'linked'],
            4 => ['parent' => 1, 'title' => 'Self-Scheduling', 'relationship' => 'linked'],
            5 => ['parent' => 3, 'title' => 'Sibling', 'relationship' => 'sub_form'],
        ];
        $f = fn (int $form, int $sort, string $label, string $type) => DependencyCheck::fieldRow($form, $sort, $label, $type, null, null);
        $c->fields = [
            10 => $f(1, 0, 'Team Name', 'TEXT'),
            11 => $f(1, 1, 'Intro', 'SECTION_HEADER'),
            12 => $f(1, 2, 'Coach Email', 'EMAIL'),
            20 => $f(2, 0, 'Student Name', 'TEXT'),
            30 => $f(3, 0, 'Guardian', 'TEXT'),
        ];

        return $c;
    }

    private static function fill(int $source, string $mode = 'start'): array
    {
        return ['fillFrom' => ['fieldId' => $source, 'mode' => $mode]];
    }

    public function testEarlierFormsAreTheFormsAboveWithALinkedFormOnTheWayDown(): void
    {
        $c = self::tree();
        $this->assertSame([2, 1], $c->earlierForms(3), 'Student Information: Student and Team');
        $this->assertSame([1], $c->earlierForms(4), 'Self-Scheduling: Team');
        $this->assertSame([], $c->earlierForms(2), 'Student: its parent is saved in the same click');
        $this->assertSame([], $c->earlierForms(1));
        $this->assertSame([2, 1], $c->earlierForms(5), 'a sub-form of a linked form: the forms above the linked form');
    }

    public function testFillFromNeedsAQuestionOfTheSameTypeWithAnAnswerOnAnEarlierForm(): void
    {
        $problem = function (int $form, mixed $config, string $type = 'TEXT'): ?string {
            $c = self::tree();
            $c->fields[99] = DependencyCheck::fieldRow($form, 5, 'Filled', $type, null, $config);
            $p = array_values(array_filter($c->problems(), fn ($p) => $p['field'] === 99));

            return $p[0]['message'] ?? null;
        };
        $pre = 'Prefill of “Filled” (Student Information): ';
        $this->assertNull($problem(3, self::fill(20)));
        $this->assertNull($problem(3, self::fill(10)));
        $this->assertNull($problem(5, self::fill(20)), 'a sub-form of a linked form');
        $this->assertNull($problem(3, null), 'no Fill from');
        $this->assertSame($pre . 'choose the question it fills from.', $problem(3, self::fill(0)));
        $this->assertSame($pre . 'the question it fills from no longer exists; choose another.', $problem(3, self::fill(77)));
        $this->assertSame($pre . '“Intro” has no answer to fill from; choose another question.', $problem(3, self::fill(11)));
        $msg = 'is not on an earlier form: only the forms above this one with a linked form on the way down are saved before it opens. Choose a question on one of those.';
        $this->assertSame($pre . '“Guardian” ' . $msg, $problem(3, self::fill(30)), 'its own form');
        $this->assertSame('Prefill of “Filled” (Student): “Team Name” ' . $msg, $problem(2, self::fill(10)), 'a sub-form');
        $this->assertSame('Prefill of “Filled” (Self-Scheduling): “Student Name” ' . $msg, $problem(4, self::fill(20)), 'not above it');
        $this->assertSame($pre . '“Coach Email” is an Email question and this one is Text; Prefill needs the same type. Choose a question of this type.', $problem(3, self::fill(12)));
        $this->assertSame($pre . 'a Section Header has no answer to fill; turn Prefill off.', $problem(3, self::fill(20), 'SECTION_HEADER'));
        $this->assertNull($problem(3, self::fill(20, 'display')));
        $this->assertNull($problem(3, self::fill(20, 'writeback')));
        $this->assertSame($pre . 'choose how it fills (“Starting value”, “Display only”, “Write back”).', $problem(3, self::fill(20, 'copy')));
        $this->assertSame($pre . 'choose the question it fills from.', $problem(3, ['fillFrom' => 'x']));
        $this->assertSame([], self::tree()->problems());
    }

    public function testDisplayOnlyAndWriteBackTakeTheQuestionTheAnswerComesFromAndNoScheduleWritesBack(): void
    {
        $c = self::tree();
        $c->fields[40] = DependencyCheck::fieldRow(2, 3, 'Name shown', 'TEXT', null, self::fill(10, 'display'));
        $c->fields[41] = DependencyCheck::fieldRow(2, 4, 'Name copy', 'TEXT', null, self::fill(10, 'start'));
        $c->fields[13] = DependencyCheck::fieldRow(1, 3, 'Slot', 'SCHEDULE', null, null);
        $c->forms[2]['relationship'] = 'linked';   // Student as a linked form, so Team is an earlier form of it
        $msg = function (array $config, string $type = 'TEXT') use ($c): ?string {
            $d = clone $c;
            $d->fields[99] = DependencyCheck::fieldRow(3, 5, 'Filled', $type, null, $config);
            $p = array_values(array_filter($d->problems(), fn ($p) => $p['field'] === 99));
            return $p[0]['message'] ?? null;
        };
        $pre = 'Prefill of “Filled” (Student Information): ';
        $this->assertSame([], $c->problems(), 'a Display only on a form below a linked form');
        // A Display only or Write back question shows the answer it comes from, not another copy
        $this->assertSame($pre . '“Name shown” is itself filled from another form; choose the question it comes from (“Team Name”, Team).', $msg(self::fill(40, 'display')));
        $this->assertSame($pre . '“Name shown” is itself filled from another form; choose the question it comes from (“Team Name”, Team).', $msg(self::fill(40, 'writeback')));
        $this->assertNull($msg(self::fill(40, 'start')), 'a starting value may come from a Display only question');
        $this->assertNull($msg(self::fill(41, 'writeback')), 'a Starting value question has its own answer');
        // A schedule question's timeslots are checked on its own form
        $this->assertSame($pre . 'a Schedule question cannot write back (its timeslots are checked on its own form); use Starting value or Display only.', $msg(self::fill(13, 'writeback'), 'SCHEDULE'));
        $this->assertNull($msg(self::fill(13, 'display'), 'SCHEDULE'));
        // A show rule cannot depend on a Display only question: it depends on the question it shows
        $c->fields[42] = DependencyCheck::fieldRow(1, 4, 'Kind', 'MULTIPLE_CHOICE', ['A', 'B'], null);
        $c->fields[43] = DependencyCheck::fieldRow(2, 5, 'Kind shown', 'MULTIPLE_CHOICE', null, self::fill(42, 'display'));
        $c->fields[44] = DependencyCheck::fieldRow(2, 6, 'Only some', 'TEXT', null, ['showWhen' => ['fieldId' => 43, 'op' => 'is', 'value' => 'A']]);
        $p = array_values(array_filter($c->problems(), fn ($p) => $p['field'] === 44));
        $this->assertSame('The show rule of “Only some” (Student): “Kind shown” is Display only; make the rule depend on the question it shows (“Kind”, Team).', $p[0]['message'] ?? null);
        // ... a Write back question can decide one (its answer changes on the page); its choices are the earlier question's
        $c->fields[43] = DependencyCheck::fieldRow(2, 5, 'Kind shown', 'MULTIPLE_CHOICE', null, self::fill(42, 'writeback'));
        $this->assertSame([], array_values(array_filter($c->problems(), fn ($p) => $p['field'] === 44)));
    }

    public function testFormSaveRefusalsCatchARelationshipOrParentChangeThatBreaksADependant(): void
    {
        $c = self::tree();
        $c->fields[99] = DependencyCheck::fieldRow(3, 5, 'Filled', 'TEXT', null, self::fill(20));
        $c->fields[98] = DependencyCheck::fieldRow(3, 6, 'Only some', 'TEXT', null, ['showWhen' => ['fieldId' => 21, 'op' => 'is', 'value' => 'A']]);
        $c->fields[21] = DependencyCheck::fieldRow(2, 1, 'Kind', 'MULTIPLE_CHOICE', ['A', 'B'], null);
        $this->assertSame([], $c->formChangeRefusals(3, 2, 'linked'));
        $this->assertSame(['Prefill of “Filled” (Student Information): “Student Name” is not on an earlier form: only the forms above this one with a linked form on the way down are saved before it opens. Choose a question on one of those.'],
            $c->formChangeRefusals(3, 2, 'sub_form'));
        $this->assertSame(['The show rule of “Only some” (Student Information): “Kind” must be on the same form or a form above it; choose a question there.'],
            $c->formChangeRefusals(3, 1, 'linked'), 'moved under Team: Student is no longer above it');
    }

    public function testAShowRuleMayDependOnAnyQuestionOfItsFormOrAFormAboveButNotOnItselfThroughOthers(): void
    {
        $c = self::tree();
        $when = fn (int $source, string $value = 'A') => ['showWhen' => ['fieldId' => $source, 'op' => 'is', 'value' => $value]];
        $choice = fn (int $form, int $sort, string $label, ?array $config = null) => DependencyCheck::fieldRow($form, $sort, $label, 'MULTIPLE_CHOICE', ['A', 'B'], $config);
        $own = fn (DependencyCheck $c, int $id) => array_column(array_filter($c->problems(), fn ($p) => $p['field'] === $id), 'message');
        // N26: a later question of the same form
        $c->fields[21] = $choice(2, 1, 'First', $when(22));
        $c->fields[22] = $choice(2, 2, 'Second');
        $this->assertSame([], $c->problems(), 'a later source on the same form');
        // ... still not a form below or beside it
        $c->fields[13] = $choice(1, 5, 'Team only', $when(22));
        $this->assertSame(['The show rule of “Team only” (Team): “Second” must be on the same form or a form above it; choose a question there.'], $own($c, 13), 'a sub-form source');
        unset($c->fields[13]);
        $c->fields[41] = $choice(4, 0, 'Sched only', $when(21));
        $this->assertSame(['The show rule of “Sched only” (Self-Scheduling): “First” must be on the same form or a form above it; choose a question there.'], $own($c, 41), 'a form beside it');
        unset($c->fields[41]);
        // A cycle, named from each question on it; a question depending on the cycle is not itself flagged
        $c->fields[22] = $choice(2, 2, 'Second', $when(23));
        $c->fields[23] = $choice(2, 3, 'Third', $when(21));
        $c->fields[24] = $choice(2, 4, 'Fourth', $when(21));
        $this->assertSame([
            'The show rule of “First” (Student): it depends on itself through “Second” → “Third”; choose a question that does not depend on this one.',
            'The show rule of “Second” (Student): it depends on itself through “Third” → “First”; choose a question that does not depend on this one.',
            'The show rule of “Third” (Student): it depends on itself through “First” → “Second”; choose a question that does not depend on this one.',
        ], array_column($c->problems(), 'message'));
        $this->assertSame([[21, 22, 23], [21, 22, 23], [21, 22, 23]], array_column($c->problems(), 'cycle'), 'each names the whole cycle');
        $c->fields[21] = $choice(2, 1, 'First', $when(21));
        $this->assertSame(['The show rule of “First” (Student): a question cannot depend on itself; choose another question.'], $own($c, 21));
        // The editor offers no question that would close a cycle
        $c->fields[21] = $choice(2, 1, 'First');
        $this->assertTrue($c->dependsOn(23, 21) && $c->dependsOn(22, 21) && $c->dependsOn(24, 21), 'Second, Third and Fourth depend on First');
        $this->assertFalse($c->dependsOn(21, 23) || $c->dependsOn(20, 21), 'First and Student Name depend on nothing');
    }

    public function testDeletingTheSourceNamesTheQuestionThatFillsFromIt(): void
    {
        $c = self::tree();
        $c->fields[99] = DependencyCheck::fieldRow(3, 5, 'Filled', 'TEXT', null, self::fill(20));
        $this->assertSame(['“Filled” (Student Information) fills from “Student Name”.'], $c->dependantsOf([20]));
        $this->assertSame([], $c->dependantsOf([20, 99]), 'both go');
    }
}
