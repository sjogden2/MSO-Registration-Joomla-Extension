<?php

use Joomla\Component\Regforms\Administrator\Service\Reminders;
use PHPUnit\Framework\TestCase;

/** Reminders for a linked form (plan Phase 7, U8): invitations, the hourly limit, which rows start ticked. */
class RemindersTest extends TestCase
{
    private static function t(int $id, string $event, string $body, int $enabled = 1): object
    {
        return (object) ['id' => $id, 'event' => $event, 'subject' => "Subject $id", 'body' => $body, 'enabled' => $enabled];
    }

    public function testInvitationsAreTheEnabledTemplatesWithTheLinkToken(): void
    {
        $templates = [
            self::t(1, 'on_submit', '<a href="[[#linkedFormURL:self-scheduling]]">Pick times</a>'),
            self::t(2, 'on_edit', 'Changed? [[#linkedFormURL: self-scheduling ]] again'),
            self::t(3, 'on_submit', '[[#linkedFormURL:self-scheduling]]', 0),               // disabled
            self::t(4, 'on_submit', '[[#linkedFormURL:student-registration]] only'),       // another form
            self::t(5, 'on_submit', 'Thanks, [[team-name]]'),                              // no link
            self::t(6, 'on_submit', '[[#linkedFormURL:self-scheduling-extra]]'),           // a longer code
        ];
        $this->assertSame([
            ['id' => 1, 'event' => 'on_submit', 'subject' => 'Subject 1', 'ticked' => true],
            ['id' => 2, 'event' => 'on_edit', 'subject' => 'Subject 2', 'ticked' => false],
        ], Reminders::invitations($templates, 'self-scheduling'));
        $this->assertSame([], Reminders::invitations($templates, 'permission'));
    }

    public function testHourlyLimit(): void
    {
        $this->assertSame(['left' => null, 'nextAt' => null], Reminders::limit(0, 500, '2026-12-13 10:00:00'), '0 = no limit');
        $this->assertSame(['left' => 7, 'nextAt' => null], Reminders::limit(10, 3, '2026-12-13 10:00:00'));
        $this->assertSame(['left' => 0, 'nextAt' => '2026-12-13 11:00:05'], Reminders::limit(10, 10, '2026-12-13 10:00:05'), 'next = oldest + 1 h');
        $this->assertSame(['left' => 0, 'nextAt' => '2026-12-13 11:00:05'], Reminders::limit(10, 12, '2026-12-13 10:00:05'), 'over the limit (submits always go)');
    }

    public function testRowsRemindedInTheLastDayStartUnticked(): void
    {
        $now = strtotime('2026-12-13 12:00:00 UTC');
        $this->assertTrue(Reminders::startsTicked(null, $now));
        $this->assertFalse(Reminders::startsTicked('2026-12-12 12:00:01', $now));
        $this->assertTrue(Reminders::startsTicked('2026-12-12 12:00:00', $now));
    }
}
