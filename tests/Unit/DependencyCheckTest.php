<?php

use Joomla\Component\Regforms\Administrator\Service\DependencyCheck;
use PHPUnit\Framework\TestCase;

/**
 * Questions that depend on other questions (admin/src/Service/DependencyCheck.php): which forms count as
 * "earlier" for an answer from an earlier form, and what is wrong with such a question's source.
 * Design: tech_docs/design/parent-fields.md.
 */
class DependencyCheckTest extends TestCase
{
    /** Stephen's tournament: Team (root) > Student (sub-form) > Student Information (linked); Team > Self-Scheduling (linked) */
    private static function tree(): DependencyCheck
    {
        $c = new DependencyCheck();
        $c->forms = [
            1 => ['parent' => 0, 'title' => 'Team', 'relationship' => 'root'],
            2 => ['parent' => 1, 'title' => 'Student', 'relationship' => 'sub_form'],
            3 => ['parent' => 2, 'title' => 'Student Information', 'relationship' => 'linked'],
            4 => ['parent' => 1, 'title' => 'Self-Scheduling', 'relationship' => 'linked'],
            5 => ['parent' => 3, 'title' => 'Sibling', 'relationship' => 'sub_form'],
        ];
        $f = fn (int $form, int $sort, string $label, string $type, ?int $source = null) => DependencyCheck::fieldRow($form, $sort, $label, $type, null, $source === null ? null : ['sourceFieldId' => $source]);
        $c->fields = [
            10 => $f(1, 0, 'Team Name', 'TEXT'),
            11 => $f(1, 1, 'Intro', 'SECTION_HEADER'),
            20 => $f(2, 0, 'Student Name', 'TEXT'),
            30 => $f(3, 0, 'Guardian', 'TEXT'),
        ];

        return $c;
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

    public function testAnAnswerFromAnEarlierFormNeedsAQuestionWithAnAnswerOnAnEarlierForm(): void
    {
        $problem = function (int $form, ?int $source): ?string {
            $c = self::tree();
            $c->fields[99] = DependencyCheck::fieldRow($form, 5, 'Shown', 'DISPLAY', null, $source === null ? null : ['sourceFieldId' => $source]);
            $p = array_values(array_filter($c->problems(), fn ($p) => $p['field'] === 99));

            return $p[0]['message'] ?? null;
        };
        $this->assertNull($problem(3, 20));
        $this->assertNull($problem(3, 10));
        $this->assertNull($problem(5, 20));
        $this->assertSame('The answer shown by "Shown" (Student Information): choose the question whose answer it shows.', $problem(3, null));
        $this->assertSame('The answer shown by "Shown" (Student Information): the question it shows no longer exists; choose another.', $problem(3, 77));
        $this->assertSame('The answer shown by "Shown" (Student Information): "Intro" has no answer to show.', $problem(3, 11));
        $msg = 'is not on an earlier form: only the forms above this one with a linked form on the way down are saved before it opens.';
        $this->assertSame('The answer shown by "Shown" (Student Information): "Guardian" ' . $msg, $problem(3, 30), 'its own form');
        $this->assertSame('The answer shown by "Shown" (Student): "Team Name" ' . $msg, $problem(2, 10), 'a sub-form');
        $this->assertSame('The answer shown by "Shown" (Self-Scheduling): "Student Name" ' . $msg, $problem(4, 20), 'not above it');
        $this->assertSame([], self::tree()->problems());
    }

    public function testFormSaveRefusalsCatchARelationshipOrParentChangeThatBreaksADependant(): void
    {
        $c = self::tree();
        $c->fields[99] = DependencyCheck::fieldRow(3, 5, 'Shown', 'DISPLAY', null, ['sourceFieldId' => 20]);
        $c->fields[98] = DependencyCheck::fieldRow(3, 6, 'Only some', 'TEXT', null, ['showWhen' => ['fieldId' => 21, 'op' => 'is', 'value' => 'A']]);
        $c->fields[21] = DependencyCheck::fieldRow(2, 1, 'Kind', 'MULTIPLE_CHOICE', ['A', 'B'], null);
        $this->assertSame([], $c->formChangeRefusals(3, 2, 'linked'));
        $this->assertSame(['The answer shown by "Shown" (Student Information): "Student Name" is not on an earlier form: only the forms above this one with a linked form on the way down are saved before it opens.'],
            $c->formChangeRefusals(3, 2, 'sub_form'));
        $this->assertSame(['The show rule of "Only some" (Student Information): "Kind" must be earlier in the same form or on a form above it.'],
            $c->formChangeRefusals(3, 1, 'linked'), 'moved under Team: Student is no longer above it');
    }

    public function testDeletingTheSourceNamesTheQuestionThatShowsIt(): void
    {
        $c = self::tree();
        $c->fields[99] = DependencyCheck::fieldRow(3, 5, 'Shown', 'DISPLAY', null, ['sourceFieldId' => 20]);
        $this->assertSame(['"Shown" (Student Information) shows the answer to "Student Name".'], $c->dependantsOf([20]));
        $this->assertSame([], $c->dependantsOf([20, 99]), 'both go');
    }
}
