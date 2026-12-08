<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * What a tournament's status allows on the public site. Every status check on the site goes
 * through here; the rules are documented in tech_docs/SECURITY.md ("Tournament status").
 *
 * Unknown statuses fail closed: not visible, no writes.
 */
final class TournamentStatus
{
    public const DRAFT = 'draft';
    public const OPEN = 'open';
    public const CLOSED = 'closed';
    /** Finished tournaments: gone from the public site for everyone; admins use the admin views. */
    public const HIDDEN = 'hidden';

    /** Every status, in workflow order (matches the ENUM of #__regforms_tournaments.status). */
    public const ALL = [self::DRAFT, self::OPEN, self::CLOSED, self::HIDDEN];

    /** Form fields are interactive and the page can submit. */
    public const MODE_LIVE = 'live';
    /** Manager preview of a draft: fields are interactive, nothing can be submitted. */
    public const MODE_PREVIEW = 'preview';
    /** Closed: stored values are shown in disabled fields, nothing can be submitted. */
    public const MODE_LOCKED = 'locked';

    /**
     * Whether the tournament's pages, summaries and read endpoints are visible to this visitor.
     * $isManager = the visitor has core.manage on com_regforms.
     */
    public static function isPublic(string $status, bool $isManager): bool
    {
        return self::displayMode($status, $isManager) !== null;
    }

    /**
     * How form pages render for this visitor; null = not visible (404).
     */
    public static function displayMode(string $status, bool $isManager): ?string
    {
        return match ($status) {
            self::OPEN => self::MODE_LIVE,
            self::CLOSED => self::MODE_LOCKED,
            self::DRAFT => $isManager ? self::MODE_PREVIEW : null,
            self::HIDDEN => null,
            default => null,
        };
    }

    /**
     * Notice shown above form and summary pages in this display mode ('' for live).
     */
    public static function notice(?string $mode): string
    {
        return match ($mode) {
            self::MODE_PREVIEW => 'Draft — preview only, submissions are disabled.',
            self::MODE_LOCKED => 'Registration is closed — entries can be viewed but not changed.',
            default => '',
        };
    }

    /**
     * Whether public submit / update / delete requests are accepted.
     */
    public static function acceptsWrites(string $status): bool
    {
        return $status === self::OPEN;
    }

    /**
     * Whether "resend email" is accepted (it re-sends stored data, it does not change it).
     */
    public static function allowsResend(string $status): bool
    {
        return $status === self::OPEN || $status === self::CLOSED;
    }
}
