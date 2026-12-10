<?php

use Joomla\Component\Regforms\Site\Service\TournamentSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TournamentSenderTest extends TestCase
{
    public function testAllowedDomainsFromTheOption(): void
    {
        $this->assertSame(['macombso.org', 'example.org'], TournamentSender::allowedDomains(' macombso.org, Example.ORG ,,', 'noreply@site.test'));
    }

    public function testAllowedDomainsDefaultToTheSiteFromAddress(): void
    {
        $this->assertSame(['site.test'], TournamentSender::allowedDomains('', 'NoReply@Site.Test'));
        $this->assertSame([], TournamentSender::allowedDomains('', ''));
        $this->assertSame([], TournamentSender::allowedDomains(' , ', 'not-an-address'));
    }

    /** from, allowed domains → null (allowed) or a part of the message */
    public static function fromCases(): array
    {
        return [
            'empty is allowed'          => ['', ['macombso.org'], null],
            'own domain'                => ['tournament@macombso.org', ['macombso.org'], null],
            'domain compared caselessly' => ['Tom@MacombSO.org', ['macombso.org'], null],
            'second listed domain'      => ['a@example.org', ['macombso.org', 'example.org'], null],
            'other domain'              => ['director@yahoo.com', ['macombso.org'], 'cannot send email as yahoo.com addresses'],
            'subdomain is another domain' => ['a@mail.macombso.org', ['macombso.org'], 'cannot send email as mail.macombso.org addresses'],
            'not an address'            => ['director', ['macombso.org'], 'not a valid email address'],
            'line break'                => ["a@macombso.org\nBcc: x@evil.test", ['macombso.org'], 'not a valid email address'],
            'no allowed domain'         => ['a@macombso.org', [], 'no sender domain'],
        ];
    }

    #[DataProvider('fromCases')]
    public function testFromError(string $from, array $domains, ?string $message): void
    {
        $error = TournamentSender::fromError($from, $domains);
        if ($message === null) {
            $this->assertNull($error);
        } else {
            $this->assertNotNull($error);
            $this->assertStringContainsString($message, $error);
        }
    }

    public function testFromErrorNamesTheAllowedDomainsAndReplyTo(): void
    {
        $error = TournamentSender::fromError('director@yahoo.com', ['macombso.org', 'example.org']);
        $this->assertStringContainsString('macombso.org, example.org', $error);
        $this->assertStringContainsString('Reply-To', $error);
    }

    public function testReplyToError(): void
    {
        $this->assertNull(TournamentSender::replyToError(''));
        $this->assertNull(TournamentSender::replyToError('director@gmail.com'));
        $this->assertStringContainsString('not a valid email address', TournamentSender::replyToError('director'));
        $this->assertStringContainsString('not a valid email address', TournamentSender::replyToError("a@b.org\r\nBcc: x@evil.test"));
    }

    public function testNameError(): void
    {
        $this->assertNull(TournamentSender::nameError('Macomb Elementary Tournament'));
        $this->assertStringContainsString('100 characters', TournamentSender::nameError(str_repeat('x', 101)));
    }

    private const SITE = ['mailfrom' => 'noreply@macombso.org', 'fromname' => 'MSO', 'replyto' => '', 'replytoname' => ''];

    public function testResolveWithNothingSetUsesTheSite(): void
    {
        $this->assertSame(
            ['from' => 'noreply@macombso.org', 'fromName' => 'MSO', 'replyTo' => '', 'replyToName' => ''],
            TournamentSender::resolve([], self::SITE)
        );
    }

    public function testResolveUsesTheSiteReplyTo(): void
    {
        $site = ['replyto' => 'office@macombso.org', 'replytoname' => 'Office'] + self::SITE;
        $this->assertSame(
            ['from' => 'noreply@macombso.org', 'fromName' => 'MSO', 'replyTo' => 'office@macombso.org', 'replyToName' => 'Office'],
            TournamentSender::resolve(['email_from' => '', 'email_from_name' => '', 'email_reply_to' => ''], $site)
        );
    }

    public function testResolveTournamentValuesWin(): void
    {
        $site = ['replyto' => 'office@macombso.org', 'replytoname' => 'Office'] + self::SITE;
        $this->assertSame(
            ['from' => 'elementary@macombso.org', 'fromName' => 'Macomb Elementary', 'replyTo' => 'director@gmail.com', 'replyToName' => ''],
            TournamentSender::resolve(['email_from' => ' elementary@macombso.org ', 'email_from_name' => 'Macomb Elementary', 'email_reply_to' => 'director@gmail.com'], $site)
        );
    }

    public function testResolveNameAloneKeepsTheSiteAddress(): void
    {
        $this->assertSame(
            ['from' => 'noreply@macombso.org', 'fromName' => 'Macomb Elementary', 'replyTo' => '', 'replyToName' => ''],
            TournamentSender::resolve(['email_from_name' => 'Macomb Elementary'], self::SITE)
        );
    }
}
