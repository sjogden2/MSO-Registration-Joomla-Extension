<?php

use Joomla\Component\Regforms\Site\Service\BounceMatch;
use Joomla\Component\Regforms\Site\Service\BounceReport;
use PHPUnit\Framework\TestCase;

/** What BounceCheck stores for a report (plan Phase 12): reports parsed from tests/Unit/fixtures/bounces/ */
class BounceMatchTest extends TestCase
{
    private static function report(string $file): array
    {
        return BounceReport::parse(file_get_contents(__DIR__ . '/fixtures/bounces/' . $file));
    }

    private static function send(array $addresses, bool $hidden = false): array
    {
        $recipients = [];
        foreach ($addresses as $i => $a) {
            $recipients[] = ['id' => 100 + $i, 'address' => $a];
        }

        return ['log_id' => 7, 'hidden' => $hidden, 'recipients' => $recipients];
    }

    public function testAFailureIsStoredAgainstTheRecipientItNames(): void
    {
        $plan = BounceMatch::rows(self::report('google-failure-nxdomain.eml'), self::send(['coach@example.org', 'Family@Example.invalid']));
        $this->assertSame(['outcome' => 'store', 'rows' => [[
            'log_id' => 7, 'recipient_id' => 101, 'address' => 'family@example.invalid', 'kind' => 'failure', 'status' => null,
            'reason' => "Address not found: DNS Error: DNS type 'mx' lookup of example.invalid responded with code NXDOMAIN Domain name not found: example.invalid For more information, go to https://support.google.com/mail/?p=BadRcptDomain",
        ]]], $plan);
    }

    public function testAnAddressThatIsNoRecipientOfTheSendIsKeptWithoutOne(): void
    {
        $plan = BounceMatch::rows(self::report('google-failure-two-recipients.eml'), self::send(['coach@example.com']));
        $this->assertSame('store', $plan['outcome']);
        $this->assertSame([['Coach@Example.com', 100, '5.1.1'], ['nobody@example.net', null, '5.2.1']],
            array_map(fn ($r) => [$r['address'], $r['recipient_id'], $r['status']], $plan['rows']));
    }

    public function testDelayedRecipientsOfAMixedReportAreNotStored(): void
    {
        $plan = BounceMatch::rows(self::report('remote-rfc3464-mailbox-full.eml'), self::send(['full@example.com', 'later@example.com']));
        $this->assertSame([['full@example.com', 100]], array_map(fn ($r) => [$r['address'], $r['recipient_id']], $plan['rows']));
    }

    public function testAnAddressNamedTwiceIsStoredOnce(): void
    {
        $report = self::report('google-failure-two-recipients.eml');
        $report['recipients'][] = ['address' => 'coach@example.COM', 'action' => 'failed', 'status' => '5.1.1', 'reason' => 'again'];
        $this->assertCount(2, BounceMatch::rows($report, self::send([]))['rows']);
    }

    public function testAnUnreadableReportOfOurSendIsKeptAsOneRow(): void
    {
        $plan = BounceMatch::rows(self::report('unknown-format-mailer-daemon.eml'), self::send(['a@example.org']));
        $this->assertSame('store', $plan['outcome']);
        $this->assertSame([['', null, 'unreadable']], array_map(fn ($r) => [$r['address'], $r['recipient_id'], $r['kind']], $plan['rows']));
    }

    public function testOtherReportsAreLeftAlone(): void
    {
        $failure = self::report('google-failure-nxdomain.eml');
        $this->assertSame(['outcome' => 'not_ours', 'rows' => []], BounceMatch::rows($failure, null), 'no logged send');
        $this->assertSame(['outcome' => 'hidden', 'rows' => []], BounceMatch::rows($failure, self::send(['family@example.invalid'], true)));
        $this->assertSame(['outcome' => 'delay', 'rows' => []], BounceMatch::rows(self::report('google-delay.eml'), self::send(['a@example.org'])));
        $noId = $failure;
        $noId['messageId'] = null;
        $this->assertSame('not_ours', BounceMatch::rows($noId, self::send(['family@example.invalid']))['outcome']);
        $this->assertSame('hidden', BounceMatch::rows(self::report('unknown-format-mailer-daemon.eml'), self::send([], true))['outcome']);
    }

    public function testTheReportIdentityComesFromItsOwnHeaders(): void
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/bounces/google-failure-nxdomain.eml');
        $this->assertSame(['id' => 'report0000.example.GMR@mx.google.com', 'date' => '2026-04-17 00:51:44'],
            BounceReport::identity(preg_split('/\r?\n\r?\n/', $raw, 2)[0]));
        $this->assertSame(['id' => null, 'date' => null], BounceReport::identity("From: a@example.org\r\nDate: not a date"));
    }
}
