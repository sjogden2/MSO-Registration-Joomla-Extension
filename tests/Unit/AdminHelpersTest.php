<?php

use Joomla\Component\Regforms\Administrator\Controller\SubmissionsController;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Model\TournamentModel;
use PHPUnit\Framework\TestCase;

class AdminHelpersTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('csvProvider')]
    public function testCsvSafe(string $in, string $out): void
    {
        $this->assertSame($out, SubmissionsController::csvSafe($in));
    }

    public static function csvProvider(): array
    {
        return [
            'formula' => ['=HYPERLINK("http://x","y")', '\'=HYPERLINK("http://x","y")'],
            'at' => ['@SUM(A1)', '\'@SUM(A1)'],
            'plus formula' => ['+cmd|x', '\'+cmd|x'],
            'minus formula' => ['-1+SUM(A1)', '\'-1+SUM(A1)'],
            'tab' => ["\tx", "'\tx"],
            'phone kept' => ['+1 (555) 123-4567', '+1 (555) 123-4567'],
            'negative number kept' => ['-42', '-42'],
            'plain' => ['Alice', 'Alice'],
            'empty' => ['', ''],
        ];
    }

    public function testSharedSessionsNeedTheSwitchAndASessionName(): void
    {
        $cfg = fn (array $p) => (object) $p;
        $this->assertTrue(RegformsHelper::sharedSessions($cfg(['shared_session' => true, 'session_name' => 'aB3dE5gH7jK9mN1p'])));
        $this->assertTrue(RegformsHelper::sharedSessions($cfg(['shared_session' => '1', 'session_name' => 'x'])), 'as configuration.php may store it');
        $this->assertFalse(RegformsHelper::sharedSessions($cfg(['shared_session' => false, 'session_name' => 'x'])));
        $this->assertFalse(RegformsHelper::sharedSessions($cfg(['shared_session' => true])), 'switched on by hand without a session name: each side keeps its own cookie');
        $this->assertFalse(RegformsHelper::sharedSessions($cfg(['shared_session' => true, 'session_name' => ' '])));
        $this->assertFalse(RegformsHelper::sharedSessions($cfg([])), 'Joomla default');
    }

    public function testManagerViewHintOnlyForStatusesWhereManagersDoMoreAndOnlyWithoutSharedSessions(): void
    {
        $off = (object) ['shared_session' => false];
        $on = (object) ['shared_session' => true, 'session_name' => 'x'];
        $this->assertStringContainsString('Shared Sessions', (string) RegformsHelper::managerViewHint('draft', $off));
        $this->assertNull(RegformsHelper::managerViewHint('draft', $on));
        $this->assertStringStartsWith('Closed: managers can still add, change and delete entries', (string) RegformsHelper::managerViewHint('closed', $off), 'N28');
        $this->assertNull(RegformsHelper::managerViewHint('closed', $on));
        foreach (['open', 'hidden'] as $status) {
            $this->assertNull(RegformsHelper::managerViewHint($status, $off), $status);
        }
    }

    public function testRemapScheduleFieldRefs(): void
    {
        [$config, $unmapped] = TournamentModel::remapScheduleFieldRefs(
            ['variant' => 'single_select', 'fieldRefs' => ['teamNumberFieldId' => 4, 'studentNameFieldId' => 7, 'studentEventsFieldId' => 99]],
            [4 => 40, 7 => 70]
        );
        $this->assertSame(['teamNumberFieldId' => 40, 'studentNameFieldId' => 70, 'studentEventsFieldId' => 0], $config['fieldRefs']);
        $this->assertSame(1, $unmapped);
        $this->assertSame('single_select', $config['variant']);
    }

    public function testEmailEventLabelsComeFromTheEditorField(): void
    {
        $this->assertSame(['on_submit' => 'On Submit', 'on_edit' => 'On Edit'], RegformsHelper::getEmailEventLabels());
    }
}
