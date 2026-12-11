<?php

use Joomla\Component\Regforms\Site\Service\ShownAnswers;
use PHPUnit\Framework\TestCase;

/**
 * What a family sees of an entry (site/src/Service/ShownAnswers.php): the summary page and the email placeholders
 * build their lists and tables from the same entries, columns and text.
 */
class ShownAnswersTest extends TestCase
{
    private static function q(int $id, string $label, int $sort, string $text, bool $inResults = true): array
    {
        return ['fieldId' => $id, 'code' => strtolower($label), 'label' => $label, 'type' => 'TEXT', 'sort' => $sort,
            'inResults' => $inResults, 'value' => $text, 'text' => $text];
    }

    public function testATableHasAColumnForEveryQuestionShownInAnEntryInFormOrderBlankWhereHidden(): void
    {
        // Entry 1 has Partner hidden (not in its list); entry 2 shows it. Seat is hidden in both.
        $entries = [
            [self::q(1, 'Name', 0, 'Cid'), self::q(3, 'Note', 3, '')],
            [self::q(1, 'Name', 0, 'Ann'), self::q(2, 'Partner', 2, 'Ben'), self::q(3, 'Note', 3, 'hi')],
        ];
        $t = ShownAnswers::table($entries);
        $this->assertSame([1 => 'Name', 2 => 'Partner', 3 => 'Note'], $t['columns'], 'form order, though entry 1 has no Partner');
        $this->assertSame([[1 => 'Cid', 2 => '', 3 => ''], [1 => 'Ann', 2 => 'Ben', 3 => 'hi']], $t['rows']);

        // Questions not shown in results (the email blocks) are left out
        $entries[1][1]['inResults'] = false;
        $t = ShownAnswers::table($entries, true);
        $this->assertSame([1 => 'Name', 3 => 'Note'], $t['columns']);
        $this->assertSame([[1 => 'Cid', 3 => ''], [1 => 'Ann', 3 => 'hi']], $t['rows']);
        $this->assertSame(['columns' => [], 'rows' => []], ShownAnswers::table([]));
    }

    public function testScheduleAnswersReadAsTimesOtherAnswersAsTyped(): void
    {
        $this->assertSame('09:00 AM', ShownAnswers::text('SCHEDULE', '09:00:selected'));
        $this->assertSame('01:30 PM', ShownAnswers::text('SCHEDULE', '13:30:selected'));
        $this->assertSame('Mon 09:00', ShownAnswers::text('SCHEDULE', 'Mon 09:00:selected'));
        $this->assertSame('Will not participate', ShownAnswers::text('SCHEDULE', 'Will not participate'));
        $this->assertSame('', ShownAnswers::text('SCHEDULE', ''));
        $this->assertSame('12:30', ShownAnswers::text('TEXT', '12:30'), 'a typed time is not a timeslot');
        $this->assertSame('a:selected', ShownAnswers::text('TEXT', 'a:selected'));
    }
}
