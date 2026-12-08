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
            'draft, manager'   => ['draft', true, true, 'test'],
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
     * status, isManager → acceptsWrites, allowsResend
     */
    public static function actionCases(): array
    {
        return [
            'draft, public'    => ['draft', false, false, false],
            'draft, manager'   => ['draft', true, true, true],
            'open, public'     => ['open', false, true, true],
            'open, manager'    => ['open', true, true, true],
            'closed, public'   => ['closed', false, false, true],
            'closed, manager'  => ['closed', true, false, true],
            'hidden, public'   => ['hidden', false, false, false],
            'hidden, manager'  => ['hidden', true, false, false],
            'unknown, manager' => ['bogus', true, false, false],
        ];
    }

    #[DataProvider('actionCases')]
    public function testActions(string $status, bool $isManager, bool $writes, bool $resend): void
    {
        $this->assertSame($writes, TournamentStatus::acceptsWrites($status, $isManager));
        $this->assertSame($resend, TournamentStatus::allowsResend($status, $isManager));
    }

    public function testStatusList(): void
    {
        $this->assertSame(['draft', 'open', 'closed', 'hidden'], TournamentStatus::ALL);
    }

    public function testEntriesMadeInDraftAreTestEntries(): void
    {
        $this->assertTrue(TournamentStatus::createsTestEntries('draft'));
        $this->assertFalse(TournamentStatus::createsTestEntries('open'));
    }
}
