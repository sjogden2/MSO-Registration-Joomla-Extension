<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Service\Placeholders;

/**
 * Reminders for a linked form (plan Phase 7, U8): which emails invite to it, which rows start ticked, and the
 * site's hourly email limit. Joomla-free. Rules: tech_docs/ADMIN.md "Reminders".
 */
final class Reminders
{
    /** A row reminded less than this long ago starts unticked */
    public const RECENT_SECONDS = 86400;

    /**
     * The invitations to a linked form: the enabled templates of its parent form whose body has
     * [[#linkedFormURL:<linked form code>]] (the token EmailService turns into the link). On submit ticked.
     *
     * @param array<int, object{id: int|string, event: string, subject: string, body: string, enabled: int|string}> $templates
     * @return array<int, array{id: int, event: string, subject: string, ticked: bool}>
     */
    public static function invitations(array $templates, string $linkedCode): array
    {
        $out = [];
        foreach ($templates as $t) {
            if (!(int) $t->enabled || !preg_match_all(Placeholders::LINKED_URL, (string) $t->body, $m)) {
                continue;
            }
            if (in_array($linkedCode, array_map('trim', $m[1]), true)) {
                $out[] = ['id' => (int) $t->id, 'event' => (string) $t->event, 'subject' => (string) $t->subject, 'ticked' => $t->event === 'on_submit'];
            }
        }

        return $out;
    }

    /**
     * The emails a self-schedule form's entries get after the Schedule Solver changed them (U11): the form's own enabled
     * emails; On edit ones start ticked (Apply marks the entries edited, as a team's own edit would).
     *
     * @param object[] $templates the linked form's templates
     * @return array[] [id, event, subject, ticked]
     */
    public static function ownEmails(array $templates): array
    {
        $out = [];
        foreach ($templates as $t) {
            if ((int) $t->enabled) {
                $out[] = ['id' => (int) $t->id, 'event' => (string) $t->event, 'subject' => (string) $t->subject, 'ticked' => $t->event === 'on_edit'];
            }
        }

        return $out;
    }

    /**
     * How many more emails the hourly limit allows now (null = no limit), and when the next one may go when none.
     *
     * @param int         $maxPerHour 0 = unlimited
     * @param int         $sentLastHour emails sent in the last hour (EmailLog::sentSince)
     * @param string|null $oldest       the oldest of them (UTC)
     * @return array{left: ?int, nextAt: ?string} nextAt UTC, only when left is 0
     */
    public static function limit(int $maxPerHour, int $sentLastHour, ?string $oldest): array
    {
        if ($maxPerHour <= 0) {
            return ['left' => null, 'nextAt' => null];
        }
        $left = max(0, $maxPerHour - $sentLastHour);

        return ['left' => $left, 'nextAt' => $left === 0 && $oldest !== null ? gmdate('Y-m-d H:i:s', strtotime($oldest . ' UTC') + 3600) : null];
    }

    /** A row starts ticked unless it was reminded in the last day (rows without an address cannot be ticked at all) */
    public static function startsTicked(?string $lastReminded, int $now): bool
    {
        return $lastReminded === null || $now - strtotime($lastReminded . ' UTC') >= self::RECENT_SECONDS;
    }
}
