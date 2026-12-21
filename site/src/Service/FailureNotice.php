<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * The email template's Failures and bounces section (plan Phase 12, step 4b): its extra placeholders, its default text,
 * what may be notified, and the recorded outcomes. Joomla-free. tech_docs/EMAIL_SYSTEM.md "Failures and bounces".
 */
final class FailureNotice
{
    /** Placeholders only the section may use (refused in the template's own subject and body) */
    public const PLACEHOLDERS = [
        'failedAddress' => 'The address that failed (a send that failed: its To addresses)',
        'failureReason' => 'Why it failed: the mail server\'s reason, one line',
        'failedSubject' => 'The subject of the email that failed',
        'failedAt' => 'When it failed (site time zone)',
    ];

    /** A bounce is notified only when it was read within this many hours of arriving in the bounce mailbox (Q12.10–11) */
    public const MAX_AGE_HOURS = 48;

    // What became of a failure's notice (email_log.notice for a failed send, email_bounces.notice for a bounce)
    public const SENT = 'sent';
    public const FAILED = 'failed';
    /** The section has no To address left once the failed address is left out */
    public const NO_RECIPIENT = 'no_recipient';
    /** The template's section is off */
    public const OFF = 'off';
    /** The template was deleted since */
    public const NO_TEMPLATE = 'no_template';
    /** Read too long after it arrived (or its arrival is unknown): admin only */
    public const TOO_OLD = 'too_old';
    /** Another report of the same failure was notified already */
    public const DUPLICATE = 'duplicate';

    public const DEFAULT_SUBJECT = 'Email not delivered: [[failedSubject]]';
    public const DEFAULT_BODY = '<p>An email from the registration system could not be delivered.</p>'
        . '<p><strong>To:</strong> [[failedAddress]]<br><strong>Subject:</strong> [[failedSubject]]<br>'
        . '<strong>When:</strong> [[failedAt]]<br><strong>Reason:</strong> [[failureReason]]</p>'
        . '<p>Please check the address. To correct it, open the registration: [[editURL]]</p>';

    /**
     * Whether a bounce may be notified: read ($readAt) within MAX_AGE_HOURS of arriving ($arrivedAt), both UTC
     * `Y-m-d H:i:s`. An unknown arrival never notifies; a bounce never notifies an old failure, however it was read.
     */
    public static function fresh(?string $arrivedAt, string $readAt): bool
    {
        if ($arrivedAt === null || $arrivedAt === '') {
            return false;
        }
        $arrived = strtotime($arrivedAt . ' UTC');
        $read = strtotime($readAt . ' UTC');

        return $arrived !== false && $read !== false && $read - $arrived <= self::MAX_AGE_HOURS * 3600;
    }

    /** The extra placeholders used in $text (by name), for the refusal outside the section */
    public static function used(string $text): array
    {
        $found = [];
        foreach (Placeholders::tokens($text) as $t) {
            if ($t['kind'] === 'simple' && isset(self::PLACEHOLDERS[$t['key']])) {
                $found[$t['key']] = true;
            }
        }

        return array_keys($found);
    }

    /** "[[failedAt]] can only be used in …" for the template's own subject or body */
    public static function outsideMessage(array $names): string
    {
        return implode(', ', array_map(fn ($n) => '[[' . $n . ']]', $names)) . (count($names) === 1 ? ' is' : ' are')
            . ' only for the Failures and bounces section. Use ' . (count($names) === 1 ? 'it' : 'them') . ' in that section\'s subject or body.';
    }
}
