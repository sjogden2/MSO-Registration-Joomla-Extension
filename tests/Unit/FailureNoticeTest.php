<?php

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\FailureNotice;
use PHPUnit\Framework\TestCase;

/** The Failures and bounces section's rules (plan Phase 12, step 4b; Q12.10–12) */
class FailureNoticeTest extends TestCase
{
    public function testOnlyABounceReadWithin48HoursOfArrivingIsFresh(): void
    {
        $this->assertTrue(FailureNotice::fresh('2026-12-20 10:00:00', '2026-12-20 10:15:00'));
        $this->assertTrue(FailureNotice::fresh('2026-12-20 10:00:00', '2026-12-22 10:00:00'), 'exactly 48 hours');
        $this->assertFalse(FailureNotice::fresh('2026-12-20 10:00:00', '2026-12-22 10:00:01'));
        $this->assertFalse(FailureNotice::fresh('2026-03-01 10:00:00', '2026-12-20 10:00:00'), 'a backlog read months later');
        $this->assertFalse(FailureNotice::fresh(null, '2026-12-20 10:00:00'), 'unknown arrival');
        $this->assertFalse(FailureNotice::fresh('', '2026-12-20 10:00:00'));
    }

    public function testTheExtraPlaceholdersAreFoundWhereverTheyAreUsed(): void
    {
        $this->assertSame(['failedAddress', 'failedAt'], FailureNotice::used('Hi [[ failedAddress ]] [[name]] [[#each:s]][[failedAt]][[/each]] [[failedAddress]]'));
        $this->assertSame([], FailureNotice::used('[[failed]] [[team:failedAddress]] [[editURL]]'));
    }

    public function testTheDefaultTextUsesEveryExtraPlaceholder(): void
    {
        foreach (array_keys(FailureNotice::PLACEHOLDERS) as $name) {
            $this->assertStringContainsString('[[' . $name . ']]', Text::_(FailureNotice::DEFAULT_SUBJECT_KEY) . Text::_(FailureNotice::DEFAULT_BODY_KEY));
        }
    }
}
