<?php

use Joomla\Component\Regforms\Site\Service\FillFrom;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use PHPUnit\Framework\TestCase;

/**
 * Fill from an earlier form (site/src/Service/FillFrom.php): the stored setting, which values a question can take,
 * and the conversion of the code-matching autofill (before 1.26.0) to explicit settings.
 */
class FillFromTest extends TestCase
{
    public function testTheSettingIsReadFromFieldConfig(): void
    {
        $this->assertSame(['fieldId' => 42, 'mode' => 'start'], FillFrom::of(['fillFrom' => ['fieldId' => 42, 'mode' => 'start']]));
        $this->assertSame(['fieldId' => 42, 'mode' => 'start'], FillFrom::of('{"fillFrom": {"fieldId": "42", "mode": "start"}}'));
        $this->assertSame(['fieldId' => 42, 'mode' => 'start'], FillFrom::of(['fillFrom' => ['fieldId' => 42]]), 'mode missing: Starting value');
        $this->assertNull(FillFrom::of(['showWhen' => []]));
        $this->assertNull(FillFrom::of(null));
        $this->assertNull(FillFrom::of(['fillFrom' => 'x']));
    }

    public function testDisplayOnlyAndWriteBackAreOneCopy(): void
    {
        $this->assertSame(['start' => 'Starting value', 'display' => 'Display only', 'writeback' => 'Write back'], FillFrom::modeNames());
        $this->assertFalse(FillFrom::isOneCopy(['fieldId' => 1, 'mode' => 'start']));
        $this->assertTrue(FillFrom::isOneCopy(['fieldId' => 1, 'mode' => 'display']));
        $this->assertTrue(FillFrom::isOneCopy(['fieldId' => 1, 'mode' => 'writeback']));
        $this->assertFalse(FillFrom::isOneCopy(null));
    }

    public function testAChoiceValueFillsOnlyWhenEveryChoiceIsOneOfTheQuestionsChoices(): void
    {
        $this->assertTrue(FillFrom::fits('TEXT', 'anything', []));
        $this->assertTrue(FillFrom::fits('MULTIPLE_CHOICE', 'B', ['A', 'B']));
        $this->assertFalse(FillFrom::fits('MULTIPLE_CHOICE', 'C', ['A', 'B']));
        $this->assertTrue(FillFrom::fits('CHECKBOX', 'A | B', ['A', 'B', 'C']));
        $this->assertFalse(FillFrom::fits('CHECKBOX', 'A | D', ['A', 'B']));
        $this->assertTrue(FillFrom::fits('LIST', ' B ', ['A', 'B']), 'trimmed like the validator');
        $this->assertFalse(FillFrom::fits('RANK', 'A | B | C', ['A', 'B']));
        $this->assertTrue(FillFrom::fits('CHECKBOX', '', ['A']), 'empty fills nothing, but fits');
    }

    /** Stephen's tree: Team (root) > Student (sub-form) > Student Information (linked); Team > Self-Scheduling (linked) */
    private static function forms(): array
    {
        $q = fn (string $code, string $type, bool $fill = false) => ['code' => $code, 'type' => $type, 'hasFill' => $fill];
        return [
            1 => ['parent' => 0, 'relationship' => 'division', 'fields' => [10 => $q('team-name', 'LIST'), 11 => $q('student-name', 'TEXT'), 12 => $q('intro', 'SECTION_HEADER')]],
            2 => ['parent' => 1, 'relationship' => 'sub_form', 'fields' => [20 => $q('student-name', 'TEXT'), 21 => $q('parent-email', 'EMAIL'), 22 => $q('team-name', 'TEXT')]],
            3 => ['parent' => 2, 'relationship' => 'linked', 'fields' => [
                30 => $q('student-name', 'TEXT'), 31 => $q('parent-email', 'EMAIL'), 32 => $q('team-name', 'TEXT'), 33 => $q('own', 'TEXT'),
                34 => $q('intro', 'TEXT'), 35 => $q('parent-email-2', 'EMAIL')]],
            4 => ['parent' => 1, 'relationship' => 'linked', 'fields' => [40 => $q('team-name', 'TEXT'), 41 => $q('student-name', 'SECTION_HEADER')]],
            5 => ['parent' => 2, 'relationship' => 'sub_form', 'fields' => [50 => $q('student-name', 'TEXT')]],
        ];
    }

    public function testTheMigrationSetsStartingValueWhereCodeMatchingFilledAndListsTypeMismatches(): void
    {
        $r = FillFrom::migrateRows(self::forms());
        // Linked forms only; the nearest form above with the code (Student before Team); same type only
        $this->assertSame([30 => 20, 31 => 21, 32 => 22], $r['set'], 'Student Information');
        $this->assertSame([['field' => 40, 'source' => 10]], $r['mismatch'], 'Self-Scheduling team-name: Text vs the team\'s Dropdown');
        // Not converted: a sub-form (50: code matching never filled it), a display-only question (41) or source (34 → 12)
        $again = self::forms();
        foreach ($r['set'] as $id => $_) {
            foreach ($again as &$form) {
                if (isset($form['fields'][$id])) {
                    $form['fields'][$id]['hasFill'] = true;
                }
            }
            unset($form);
        }
        $this->assertSame(['set' => [], 'mismatch' => [['field' => 40, 'source' => 10]]], FillFrom::migrateRows($again), 'repeatable: a question with Fill from is left alone');
    }

    /** 13b step 5c (M7): multi-column questions fill from each other when their column codes and key column match. */
    public function testMultiColumnQuestionsNeedTheSameCodesAndKey(): void
    {
        $table = fn (array $cols, int $key) => MultiColumn::table(['table' => ['columns' => $cols, 'key' => $key, 'rows' => []]]);
        $a = $table([['id' => 1, 'label' => 'School', 'code' => 'school'], ['id' => 2, 'label' => 'No', 'code' => 'number']], 2);
        $sameOtherIds = $table([['id' => 8, 'label' => 'Number', 'code' => 'number'], ['id' => 9, 'label' => 'S', 'code' => 'school']], 8);
        $this->assertTrue(FillFrom::sameColumns($a, $sameOtherIds), 'other ids, order and labels');
        $this->assertFalse(FillFrom::sameColumns($a, $table([['id' => 8, 'label' => 'Number', 'code' => 'number'], ['id' => 9, 'label' => 'S', 'code' => 'school']], 9)), 'another key column');
        $this->assertFalse(FillFrom::sameColumns($a, $table([['id' => 1, 'label' => 'School', 'code' => 'school']], 1)), 'a column fewer');
        $this->assertFalse(FillFrom::sameColumns($a, $table([['id' => 1, 'label' => 'School', 'code' => 'school'], ['id' => 2, 'label' => 'No', 'code' => 'team']], 2)), 'another code');
        $this->assertFalse(FillFrom::sameColumns($a, $table([['id' => 1, 'label' => 'School', 'code' => 'district'], ['id' => 2, 'label' => 'No', 'code' => 'number']], 2)), 'another non-key code, same key');
    }
}
