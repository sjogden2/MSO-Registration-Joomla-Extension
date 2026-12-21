<?php

use Joomla\Component\Regforms\Site\Service\EmailState;
use Joomla\Component\Regforms\Site\Service\FailureNotice;
use PHPUnit\Framework\TestCase;

/** Failed and bounced addresses per entry (plan Phase 12 step 5, Q12.9): the latest email to an address decides */
class EmailStateTest extends TestCase
{
    private array $logs = [];
    private array $recipients = [];
    private array $bounces = [];
    private int $next = 1;

    /** A logged send of entry $entry: $to = [address => kind] (kind field | fixed | tournament); returns its log id */
    private function send(int $entry, array $to, string $status = 'sent', array $extra = []): int
    {
        $id = $this->next++;
        $this->logs[] = $extra + ['id' => $id, 'submission_id' => $entry, 'source' => 'submit', 'status' => $status, 'notice' => null,
            'sent_at' => "2026-12-2$id 10:00:00", 'subject' => "Email $id", 'error' => $status === 'failed' ? 'could not be sent (ref R)' : null,
            'recipients' => implode(', ', array_keys($to))];
        foreach ($to as $address => $kind) {
            $this->recipients[$id][] = ['id' => $id * 100 + count($this->recipients[$id] ?? []), 'address' => $address, 'kind' => $kind,
                'field_id' => $kind === 'field' ? 7 : null];
        }

        return $id;
    }

    /** A stored report of $log about $address (null recipient when the address is not one of the send's) */
    private function bounce(int $log, string $address, ?string $notice = null, string $kind = 'failure'): void
    {
        $rcpt = null;
        foreach ($this->recipients[$log] ?? [] as $r) {
            if (strtolower($r['address']) === strtolower($address)) {
                $rcpt = $r['id'];
            }
        }
        $this->bounces[$log][] = ['id' => 1000 + count($this->bounces, COUNT_RECURSIVE), 'recipient_id' => $kind === 'unreadable' ? null : $rcpt,
            'address' => $kind === 'unreadable' ? '' : $address, 'kind' => $kind, 'reason' => "550 5.1.1 no such user $address", 'notice' => $notice,
            'when' => '2026-12-29 09:00:00'];
    }

    private function state(): array
    {
        return EmailState::compute($this->logs, $this->recipients, $this->bounces);
    }

    /** entry => [address => state/notice] */
    private function brief(): array
    {
        $out = [];
        foreach ($this->state()['entries'] as $entry => $items) {
            foreach ($items as $i) {
                $out[$entry][$i['key']] = $i['state'] . ($i['notice'] ? '/' . $i['notice'] : '');
            }
        }

        return $out;
    }

    public function testABouncedAddressFlagsTheEntryUntilALaterEmailToItGoesOutWithoutABounce(): void
    {
        $a = $this->send(1, ['coach@example.org' => 'field']);
        $this->bounce($a, 'Coach@example.org', FailureNotice::SENT);
        $this->assertSame([1 => ['coach@example.org' => 'bounced/sent']], $this->brief());

        // An email to another address (another template, another person) does not clear it
        $this->send(1, ['parent@example.org' => 'field']);
        $this->assertSame([1 => ['coach@example.org' => 'bounced/sent']], $this->brief());

        // The same address again, delivered: cleared
        $this->send(1, ['coach@example.org' => 'field']);
        $this->assertSame([], $this->brief());

        // ... and bounced again: flagged again, from the latest email
        $c = $this->send(1, ['coach@example.org' => 'field']);
        $this->bounce($c, 'coach@example.org', FailureNotice::TOO_OLD);
        $this->assertSame([1 => ['coach@example.org' => 'bounced/too_old']], $this->brief());
        $this->assertSame($c, $this->state()['entries'][1][0]['log_id']);
    }

    public function testAFailedSendFlagsTheEntrysAddressesButNotTheTournamentBcc(): void
    {
        $this->send(2, ['coach@example.org' => 'field', 'org@example.org' => 'fixed', 'copy@example.org' => 'tournament'], 'failed', ['notice' => FailureNotice::OFF]);
        $this->assertSame([2 => ['coach@example.org' => 'failed/off', 'org@example.org' => 'failed/off']], $this->brief());
        $this->assertSame('could not be sent (ref R)', $this->state()['entries'][2][0]['reason']);
        // Entries are separate: another entry's delivered email to the same address clears nothing here
        $this->send(3, ['coach@example.org' => 'field', 'org@example.org' => 'fixed']);
        $this->assertSame([2 => ['coach@example.org' => 'failed/off', 'org@example.org' => 'failed/off']], $this->brief());
        $this->send(2, ['coach@example.org' => 'field', 'org@example.org' => 'fixed']);
        $this->assertSame([], $this->brief());
    }

    public function testAFixedOrBccAddressThatBouncedIsTheTournamentsOnceAndFlagsNoEntry(): void
    {
        $a = $this->send(4, ['coach@example.org' => 'field', 'org@example.org' => 'fixed', 'copy@example.org' => 'tournament']);
        $this->bounce($a, 'org@example.org');
        $this->bounce($a, 'copy@example.org');
        $b = $this->send(5, ['coach2@example.org' => 'field', 'org@example.org' => 'fixed']);
        $this->bounce($b, 'org@example.org');
        $state = $this->state();
        $this->assertSame([], $state['entries']);
        $this->assertSame(['org@example.org', 'copy@example.org'], array_keys($state['tournament']));
        $this->assertSame([$b, $a], array_column($state['tournament'], 'log_id'), 'org@: the latest bounce; copy@: not sent since');
        // A later email to it that does not bounce clears it, whichever entry it was for
        $this->send(6, ['org@example.org' => 'fixed', 'copy@example.org' => 'tournament']);
        $this->assertSame([], $this->state()['tournament']);
    }

    public function testFailureNoticesNeverDecideAnEntrysState(): void
    {
        $a = $this->send(7, ['coach@example.org' => 'field'], 'failed', ['notice' => FailureNotice::FAILED]);
        // The notice went to the coach (a recipient question of the notice) and to the organisers; it bounced at the organisers
        $n = $this->send(7, ['coach@example.org' => 'field', 'org@example.org' => 'fixed'], 'sent', ['source' => 'notice']);
        $this->bounce($n, 'org@example.org');
        $state = $this->state();
        $this->assertSame([7 => ['coach@example.org' => 'failed/failed']], $this->brief(), 'a delivered notice does not clear the failure');
        $this->assertSame(['org@example.org'], array_keys($state['tournament']), 'the notice\'s fixed address is the tournament\'s');
        $this->assertSame($a, $state['entries'][7][0]['log_id']);
        // A failed notice sets nothing either
        $this->send(8, ['x@example.org' => 'field'], 'failed', ['source' => 'notice']);
        $this->assertArrayNotHasKey(8, $this->state()['entries']);
    }

    public function testASendLoggedBeforeThePerAddressRowsFlagsTheEntryUntilAnyLaterEmailOfItIsSent(): void
    {
        $this->logs[] = ['id' => 90, 'submission_id' => 9, 'source' => 'reminder', 'status' => 'failed', 'notice' => null, 'sent_at' => '2026-01-01 10:00:00',
            'subject' => 'Old', 'error' => 'ref X1', 'recipients' => 'bob@example.org'];
        $this->assertSame([9 => ['legacy' => 'failed']], $this->brief());
        $this->assertSame('bob@example.org', $this->state()['entries'][9][0]['address']);
        $this->logs[] = ['id' => 91, 'submission_id' => 9, 'source' => 'reminder', 'status' => 'sent', 'notice' => null, 'sent_at' => '2026-01-02 10:00:00',
            'subject' => 'Old', 'error' => null, 'recipients' => 'bob@example.org'];
        $this->assertSame([], $this->brief());
        // A later per-address send also clears it
        $this->logs[] = ['id' => 92, 'submission_id' => 9, 'source' => 'reminder', 'status' => 'failed', 'notice' => null, 'sent_at' => '2026-01-03 10:00:00',
            'subject' => 'Old', 'error' => 'ref X2', 'recipients' => 'bob@example.org'];
        $this->next = 93;
        $this->send(9, ['bob@example.org' => 'field']);
        $this->assertSame([], $this->brief());
    }

    public function testAReportNamingNoAddressOfTheEmailStaysUntilALaterEmailOfTheEntryGoesOutWithoutAnyReport(): void
    {
        $a = $this->send(10, ['coach@example.org' => 'field']);
        $this->bounce($a, '', null, 'unreadable');
        $this->bounce($a, 'alias@example.org');
        $items = $this->state()['entries'][10];
        $this->assertSame(['report', 'report'], array_column($items, 'kind'));
        $this->assertSame('alias@example.org is not an address this email went to: 550 5.1.1 no such user alias@example.org', $items[1]['reason']);
        // A later email with a report of its own keeps them
        $b = $this->send(10, ['parent@example.org' => 'field']);
        $this->bounce($b, 'parent@example.org');
        $this->assertCount(3, $this->state()['entries'][10]);
        // One without any report clears the reports (not the bounced address)
        $this->send(10, ['coach@example.org' => 'field']);
        $this->assertSame([10 => ['parent@example.org' => 'bounced']], $this->brief());
    }

    public function testTheFirstReportOfAnAddressHoldsItsNotice(): void
    {
        $a = $this->send(11, ['coach@example.org' => 'field']);
        $this->bounce($a, 'coach@example.org', FailureNotice::SENT);
        $this->bounce($a, 'coach@example.org', FailureNotice::DUPLICATE);
        $this->assertSame([11 => ['coach@example.org' => 'bounced/sent']], $this->brief());
    }

    public function testTheFlagShowsTheWorstItemAndListsEveryOne(): void
    {
        $item = fn (string $state, ?string $notice, string $address = 'a@example.org') => ['address' => $address, 'kind' => 'field', 'state' => $state,
            'notice' => $notice, 'reason' => 'why', 'when' => '2026-12-20 10:00:00'];
        $this->assertNull(EmailState::flag([]));
        $f = EmailState::flag([$item('bounced', FailureNotice::SENT)]);
        $this->assertSame(['Bounced · notified', 'pending', ['bounced', 'notified']], [$f['label'], $f['tone'], $f['tokens']]);
        $f = EmailState::flag([$item('failed', FailureNotice::SENT), $item('bounced', FailureNotice::TOO_OLD, 'b@example.org')]);
        $this->assertSame(['Bounced', 'error'], [$f['label'], $f['tone']]);
        $this->assertSame(['failed', 'notified', 'bounced', 'not-notified'], $f['tokens']);
        $this->assertSame("a@example.org: could not be sent 2026-12-20 10:00:00 UTC (why) · notice sent\n"
            . 'b@example.org: bounced 2026-12-20 10:00:00 UTC (why) · not notified: read more than 48 hours after it arrived', $f['title']);
        $f = EmailState::flag([$item('bounced', null), $item('failed', FailureNotice::FAILED), $item('failed', FailureNotice::OFF)]);
        $this->assertSame(['Notification failed', 'error'], [$f['label'], $f['tone']]);
        $this->assertSame('Email failed', EmailState::flag([$item('bounced', FailureNotice::SENT), $item('failed', null)])['label']);
        $this->assertSame('Email failed · notified', EmailState::flag([$item('failed', FailureNotice::SENT), $item('bounced', FailureNotice::SENT)])['label']);
        $this->assertSame('a@example.org: bounced 20 Dec (why) · not notified', EmailState::flag([$item('bounced', null)], fn () => '20 Dec')['title']);
    }

    public function testNoticeTextNamesWhyNobodyWasTold(): void
    {
        $this->assertSame('not notified: a tournament address', EmailState::noticeText(null, 'fixed'));
        $this->assertSame('not notified: open the report in the bounce mailbox', EmailState::noticeText(null, 'report'));
        $this->assertSame('not notified: the template’s notice is off', EmailState::noticeText(FailureNotice::OFF));
        foreach ([FailureNotice::SENT, FailureNotice::FAILED, FailureNotice::NO_RECIPIENT, FailureNotice::NO_TEMPLATE, FailureNotice::DUPLICATE] as $n) {
            $this->assertNotSame('not notified', EmailState::noticeText($n), $n);
        }
    }
}
