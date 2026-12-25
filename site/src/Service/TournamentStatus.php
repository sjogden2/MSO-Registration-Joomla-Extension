<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * What a tournament's status allows on the public site. Every status check on the site goes
 * through here; the rules are documented in tech_docs/SECURITY.md ("Tournament status").
 *
 * $isManager: the visitor has core.manage on com_regforms. For write actions the caller must also
 * have checked the session's CSRF token (manager writes to draft and closed tournaments come from a logged-in session).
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
    /** Draft, managers only: works like live; what is submitted is stored as test entries. */
    public const MODE_TEST = 'test';
    /** Closed: stored values are shown in disabled fields, nothing can be submitted. */
    public const MODE_LOCKED = 'locked';
    /** Closed, managers only (N28): works like live, real entries; the notice says the tournament is closed. */
    public const MODE_MANAGER = 'manager';

    /**
     * Whether the tournament's pages, summaries and read endpoints are visible to this visitor.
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
            self::CLOSED => $isManager ? self::MODE_MANAGER : self::MODE_LOCKED,
            self::DRAFT => $isManager ? self::MODE_TEST : null,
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
            self::MODE_TEST => 'Draft — test mode: entries you submit are saved as test entries and emails are sent. Delete them before opening registration.',
            self::MODE_LOCKED => 'Registration is closed — entries can be viewed but not changed.',
            self::MODE_MANAGER => 'Registration is closed — you are editing as a manager.',
            default => '',
        };
    }

    /** Whether this display mode writes as a manager, so its pages carry the session's CSRF token. */
    public static function needsSessionToken(?string $mode): bool
    {
        return $mode === self::MODE_TEST || $mode === self::MODE_MANAGER;
    }

    /**
     * Whether submit / update / delete requests are accepted. Managers may also write to draft (test entries) and
     * closed tournaments (real entries, N28); hidden accepts nothing.
     */
    public static function acceptsWrites(string $status, bool $isManager): bool
    {
        return $status === self::OPEN || ($isManager && ($status === self::DRAFT || $status === self::CLOSED));
    }

    /**
     * Whether "resend email" is accepted (it re-sends stored data, it does not change it).
     */
    public static function allowsResend(string $status, bool $isManager): bool
    {
        return $status === self::OPEN || $status === self::CLOSED || ($status === self::DRAFT && $isManager);
    }

    /**
     * Whether submissions made in this status are test entries (#__regforms_submissions.is_test).
     * Entries added later under a test entry inherit the flag.
     */
    public static function createsTestEntries(string $status): bool
    {
        return $status === self::DRAFT;
    }
}
