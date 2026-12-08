<?php

use Joomla\Component\Regforms\Site\Service\TournamentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TournamentStatusTest extends TestCase
{
    /**
     * status, isManager → isPublic, displayMode
     */
    public static function visibilityCases(): array
    {
        return [
            'draft, public'    => ['draft', false, false, null],
            'draft, manager'   => ['draft', true, true, 'preview'],
            'open, public'     => ['open', false, true, 'live'],
            'open, manager'    => ['open', true, true, 'live'],
            'closed, public'   => ['closed', false, true, 'locked'],
            'closed, manager'  => ['closed', true, true, 'locked'],
            'hidden, public'   => ['hidden', false, false, null],
            'hidden, manager'  => ['hidden', true, false, null],
            'unknown, public'  => ['bogus', false, false, null],
            'unknown, manager' => ['bogus', true, false, null],
            'empty, manager'   => ['', true, false, null],
        ];
    }

    #[DataProvider('visibilityCases')]
    public function testVisibility(string $status, bool $isManager, bool $public, ?string $mode): void
    {
        $this->assertSame($public, TournamentStatus::isPublic($status, $isManager));
        $this->assertSame($mode, TournamentStatus::displayMode($status, $isManager));
    }

    /**
     * status → acceptsWrites, allowsResend
     */
    public static function actionCases(): array
    {
        return [
            'draft'   => ['draft', false, false],
            'open'    => ['open', true, true],
            'closed'  => ['closed', false, true],
            'hidden'  => ['hidden', false, false],
            'unknown' => ['bogus', false, false],
        ];
    }

    public function testStatusList(): void
    {
        $this->assertSame(['draft', 'open', 'closed', 'hidden'], TournamentStatus::ALL);
    }

    #[DataProvider('actionCases')]
    public function testActions(string $status, bool $writes, bool $resend): void
    {
        $this->assertSame($writes, TournamentStatus::acceptsWrites($status));
        $this->assertSame($resend, TournamentStatus::allowsResend($status));
    }
}
