<?php

use Joomla\Component\Regforms\Site\Service\BounceReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Delivery reports (bounces) as they arrive in the bounce mailbox (plan Phase 12). google-failure-nxdomain.eml is the
 * real Google bounce Stephen sent (2026-12-19) with its addresses replaced; the others follow RFC 3464 shapes.
 */
class BounceReportTest extends TestCase
{
    private static function raw(string $name): string
    {
        return file_get_contents(__DIR__ . '/fixtures/bounces/' . $name);
    }

    public static function reports(): array
    {
        return [
            // Google's own format: an empty delivery-status part; the address from X-Failed-Recipients, the reason from the text
            'Google, domain not found' => ['google-failure-nxdomain.eml', [
                'kind' => 'failure',
                'messageId' => 'bounceTest0riginal1d0000000000000000000000@example.org',
                'subject' => 'Science Olympiad Registration for Ann Example',
                'recipients' => [
                    ['address' => 'family@example.invalid', 'action' => 'failed', 'status' => null,
                        'reason' => "Address not found: DNS Error: DNS type 'mx' lookup of example.invalid responded with code NXDOMAIN"
                            . ' Domain name not found: example.invalid For more information, go to https://support.google.com/mail/?p=BadRcptDomain'],
                ],
            ]],
            // Status blocks filled in: one entry per recipient; Google's text where it names the address, else the diagnostic
            'Google, two recipients, quoted-printable' => ['google-failure-two-recipients.eml', [
                'kind' => 'failure',
                'messageId' => 'two-rcpt-1@example.org',
                'subject' => 'Registration for Téam 7',
                'recipients' => [
                    ['address' => 'Coach@Example.com', 'action' => 'failed', 'status' => '5.1.1',
                        'reason' => "Address not found: The email account that you tried to reach does not exist. Please try double-checking the recipient's email address for typos."],
                    ['address' => 'nobody@example.net', 'action' => 'failed', 'status' => '5.2.1',
                        'reason' => '550 5.2.1 The email account that you tried to reach is disabled.'],
                ],
            ]],
            'Google, delay' => ['google-delay.eml', [
                'kind' => 'delay',
                'messageId' => 'delayed-1@example.org',
                'subject' => 'Welcome',
                'recipients' => [],
            ]],
            // Another server's report after it accepted the email: base64 text, LF line endings, one failed and one delayed
            'remote server, RFC 3464' => ['remote-rfc3464-mailbox-full.eml', [
                'kind' => 'failure',
                'messageId' => 'remote-1@example.org',
                'subject' => 'Welcome',
                'recipients' => [
                    ['address' => 'full@example.com', 'action' => 'failed', 'status' => '5.2.2', 'reason' => '552 5.2.2 Mailbox full'],
                    ['address' => 'later@example.com', 'action' => 'delayed', 'status' => '4.4.7', 'reason' => 'Status 4.4.7'],
                ],
            ]],
            // From a mail system but nothing readable: kept (with the Message-ID it quotes) so it can be listed, not dropped
            'mailer-daemon, unknown format' => ['unknown-format-mailer-daemon.eml', [
                'kind' => 'unreadable',
                'messageId' => 'odd-1@example.org',
                'subject' => null,
                'recipients' => [],
            ]],
        ];
    }

    #[DataProvider('reports')]
    public function testParse(string $file, array $expected): void
    {
        $this->assertSame($expected, BounceReport::parse(self::raw($file)));
    }

    #[DataProvider('reports')]
    public function testEveryReportIsACandidateFromItsHeadersAlone(string $file): void
    {
        $raw = self::raw($file);
        $this->assertTrue(BounceReport::isCandidate(preg_split('/\r?\n\r?\n/', $raw, 2)[0]));
    }

    public static function notReports(): array
    {
        return ['a reply' => ['not-a-report-reply.eml'], 'an out-of-office' => ['not-a-report-out-of-office.eml']];
    }

    #[DataProvider('notReports')]
    public function testOtherMailIsNotAReport(string $file): void
    {
        $raw = self::raw($file);
        $this->assertFalse(BounceReport::isCandidate(preg_split('/\r?\n\r?\n/', $raw, 2)[0]));
        $this->assertNull(BounceReport::parse($raw));
    }

    public function testAReportIsACandidateWhateverItsSenderIsCalled(): void
    {
        // An RFC 3464 report from a sender not named like a mail system, without X-Failed-Recipients: its type decides
        $raw = str_replace('From: postmaster@example.com', 'From: Example Mail <notifications@example.com>', self::raw('remote-rfc3464-mailbox-full.eml'));
        $this->assertTrue(BounceReport::isCandidate(preg_split('/\r?\n\r?\n/', $raw, 2)[0]));
        $this->assertSame('full@example.com', BounceReport::parse($raw)['recipients'][0]['address']);
    }

    public function testADelayStaysADelayEvenWithFailedRecipientsNamed(): void
    {
        $raw = str_replace("In-Reply-To: <delayed-1@example.org>\r\n", "In-Reply-To: <delayed-1@example.org>\r\nX-Failed-Recipients: slow@example.com\r\n", self::raw('google-delay.eml'));
        $this->assertStringContainsString('X-Failed-Recipients', $raw);
        $this->assertSame('delay', BounceReport::parse($raw)['kind']);
    }

    public function testABase64TextPartIsDecoded(): void
    {
        $raw = self::raw('google-failure-nxdomain.eml');
        $this->assertSame(1, preg_match('/(Content-Type: text\/plain; charset="UTF-8"\r\n)\r\n(.*?)(\r\n--0000000000005a6835064f9d5ae7)/s', $raw, $m));
        $encoded = str_replace($m[0], $m[1] . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($m[2]), 76, "\r\n") . $m[3], $raw);
        $this->assertSame(BounceReport::parse($raw), BounceReport::parse($encoded));
    }

    public function testLineEndingsDoNotMatter(): void
    {
        $crlf = self::raw('google-failure-nxdomain.eml');
        $this->assertStringContainsString("\r\n", $crlf);
        $this->assertSame(BounceReport::parse($crlf), BounceReport::parse(str_replace("\r\n", "\n", $crlf)));
    }

    public function testAReasonIsOneLineOf500CharactersAtMost(): void
    {
        $long = str_replace('Diagnostic-Code: smtp;552 5.2.2 Mailbox full', 'Diagnostic-Code: smtp;552 5.2.2 ' . str_repeat('very ', 200) . "\n long", self::raw('remote-rfc3464-mailbox-full.eml'));
        $reason = BounceReport::parse($long)['recipients'][0]['reason'];
        $this->assertSame(500, mb_strlen($reason));
        $this->assertStringNotContainsString("\n", $reason);
    }
}
