<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

/**
 * Which emails of an entry failed or bounced, per address (plan Phase 12 step 5, Q12.9): the latest email of the entry
 * to an address decides. A send that failed or bounced flags it until a later one to the same address goes out without
 * a bounce, or the question that gave the address no longer holds it. Failure notices never decide. A bounce of a fixed
 * or tournament BCC address is the tournament's (once per address, cleared the same way), never an entry's.
 * tech_docs/EMAIL_SYSTEM.md "What the admin sees".
 */
final class EmailState
{
    public const FAILED = 'failed';
    public const BOUNCED = 'bounced';

    /** Kinds of an item besides EmailLog's address kinds */
    public const KIND_REPORT = 'report';
    public const KIND_LEGACY = 'legacy';

    public function __construct(private DatabaseInterface $db)
    {
    }

    /**
     * The entries' failed and bounced addresses.
     *
     * @param int[] $entryIds
     * @return array<int, list<array>> entry id => items (compute()), oldest first
     */
    public function ofEntries(array $entryIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $entryIds))));
        if (!$ids) {
            return [];
        }
        $logs = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $logs = array_merge($logs, $this->logs('l.submission_id IN (' . implode(',', $chunk) . ')'));
        }

        return $this->stillHeld(self::compute($logs, ...$this->details($logs))['entries']);
    }

    /**
     * A tournament's entries with failed or bounced addresses, and its own addresses that bounced.
     *
     * @return array{entries: array<int, list<array>>, tournament: list<array>}
     */
    public function ofTournament(int $tournamentId): array
    {
        $logs = $this->logs('l.tournament_id = ' . $tournamentId);
        $state = self::compute($logs, ...$this->details($logs));

        return ['entries' => $this->stillHeld($state['entries']), 'tournament' => array_values($state['tournament'])];
    }

    /**
     * Joomla-free core (apart from its words, Text). $logs ordered by id; $recipients and $bounces keyed by log id (bounces ordered by id).
     *
     * An item: entry, key, address, kind (field | fixed | tournament | report | legacy), field_id, state (failed |
     * bounced), notice (FailureNotice outcome or null), reason, when (UTC), log_id, subject.
     *
     * @param list<array{id: int, submission_id: int, source: string, status: string, notice: ?string, sent_at: string, subject: string, error: ?string, recipients: string}> $logs
     * @param array<int, list<array{id: int, address: string, kind: string, field_id: ?int}>> $recipients
     * @param array<int, list<array{id: int, recipient_id: ?int, address: string, kind: string, reason: string, notice: ?string, when: string}>> $bounces
     * @return array{entries: array<int, list<array>>, tournament: array<string, array>}
     */
    public static function compute(array $logs, array $recipients, array $bounces): array
    {
        $entries = [];
        $tournament = [];
        foreach ($logs as $log) {
            $logId = (int) $log['id'];
            $entry = (int) $log['submission_id'];
            $rcpts = $recipients[$logId] ?? [];
            $logBounces = $bounces[$logId] ?? [];
            // The first report about an address holds its notice; a later one is a duplicate
            $bounceOf = [];
            $reports = [];
            foreach ($logBounces as $b) {
                if ($b['recipient_id'] === null) {
                    $reports[] = $b;
                } else {
                    $bounceOf[(int) $b['recipient_id']] ??= $b;
                }
            }
            $base = ['entry' => $entry, 'log_id' => $logId, 'subject' => (string) $log['subject']];

            if ($log['source'] === EmailLog::NOTICE) {
                // A notice never decides an entry's state; its fixed and BCC addresses are the tournament's
                foreach ($rcpts as $r) {
                    if ($r['kind'] !== EmailLog::KIND_FIELD && $log['status'] === 'sent') {
                        self::tournamentAddress($tournament, $r, $bounceOf[(int) $r['id']] ?? null, $base);
                    }
                }
                continue;
            }

            if (!$rcpts) {
                // Logged before the per-address rows (1.36.0): the email as a whole, as before
                if ($log['status'] === 'failed') {
                    $entries[$entry]['legacy'] = $base + ['key' => 'legacy', 'address' => (string) $log['recipients'], 'kind' => self::KIND_LEGACY,
                        'field_id' => null, 'state' => self::FAILED, 'notice' => $log['notice'] ?? null, 'reason' => (string) $log['error'], 'when' => $log['sent_at']];
                } elseif ($log['status'] === 'sent') {
                    unset($entries[$entry]['legacy']);
                }
                continue;
            }
            if ($log['status'] === 'sent') {
                unset($entries[$entry]['legacy']);
            }

            foreach ($rcpts as $r) {
                $key = strtolower($r['address']);
                $item = $base + ['key' => $key, 'address' => $r['address'], 'kind' => $r['kind'], 'field_id' => $r['field_id'] !== null ? (int) $r['field_id'] : null];
                if ($r['kind'] === EmailLog::KIND_TOURNAMENT) {
                    if ($log['status'] === 'sent') {
                        self::tournamentAddress($tournament, $r, $bounceOf[(int) $r['id']] ?? null, $base);
                    }
                    continue;
                }
                if ($log['status'] === 'failed') {
                    $entries[$entry][$key] = $item + ['state' => self::FAILED, 'notice' => $log['notice'] ?? null, 'reason' => (string) $log['error'], 'when' => $log['sent_at']];
                } elseif ($log['status'] === 'sent') {
                    $b = $bounceOf[(int) $r['id']] ?? null;
                    if ($b !== null && $r['kind'] === EmailLog::KIND_FIELD) {
                        $entries[$entry][$key] = $item + ['state' => self::BOUNCED, 'notice' => $b['notice'], 'reason' => self::reason($b), 'when' => $b['when']];
                    } else {
                        unset($entries[$entry][$key]);
                        if ($r['kind'] === EmailLog::KIND_FIXED) {
                            self::tournamentAddress($tournament, $r, $b, $base);
                        }
                    }
                }
            }

            // Reports that name no address of the email (unreadable, or another address): the entry's until a later
            // email of it goes out without any report
            if ($log['status'] === 'sent') {
                if (!$logBounces) {
                    foreach (array_keys($entries[$entry] ?? []) as $key) {
                        if (str_starts_with($key, 'report:')) {
                            unset($entries[$entry][$key]);
                        }
                    }
                }
                foreach ($reports as $b) {
                    $entries[$entry]['report:' . (int) $b['id']] = $base + ['key' => 'report:' . (int) $b['id'], 'address' => $b['address'],
                        'kind' => self::KIND_REPORT, 'field_id' => null, 'state' => self::BOUNCED, 'notice' => null, 'reason' => self::reason($b), 'when' => $b['when']];
                }
            }
        }

        return [
            'entries' => array_filter(array_map(fn ($items) => array_values($items), $entries)),
            'tournament' => $tournament,
        ];
    }

    /** A fixed or tournament BCC address of a send that went out: bounced (the tournament's to fix) or cleared */
    private static function tournamentAddress(array &$tournament, array $r, ?array $bounce, array $base): void
    {
        $key = strtolower($r['address']);
        if ($bounce === null) {
            unset($tournament[$key]);

            return;
        }
        $tournament[$key] = $base + ['key' => $key, 'address' => $r['address'], 'kind' => $r['kind'], 'field_id' => null,
            'state' => self::BOUNCED, 'notice' => null, 'reason' => self::reason($bounce), 'when' => $bounce['when']];
    }

    private static function reason(array $b): string
    {
        $reason = trim((string) $b['reason']);
        if ($b['recipient_id'] === null && $b['kind'] === 'failure') {
            return $reason !== '' ? Text::sprintf('COM_REGFORMS_EMAIL_NOT_OURS_BECAUSE', $b['address'], $reason) : Text::sprintf('COM_REGFORMS_EMAIL_NOT_OURS', $b['address']);
        }

        return $reason;
    }

    /**
     * The chip of an entry's (or a row's) items, or null: the worst one decides the label, the title lists every one.
     * tokens: what the Emails filter matches (failed, bounced, notified, not-notified).
     *
     * @return ?array{label: string, tone: string, title: string, tokens: list<string>}
     */
    public static function flag(array $items, ?callable $time = null): ?array
    {
        if (!$items) {
            return null;
        }
        $time ??= fn (string $utc) => $utc . ' UTC';
        // worst first: the language keys of the chip labels
        $rank = ['NOTICE_FAILED', 'FAILED', 'BOUNCED', 'FAILED_NOTIFIED', 'BOUNCED_NOTIFIED'];
        $worst = null;
        $tokens = [];
        $lines = [];
        foreach ($items as $i) {
            $notified = $i['notice'] === FailureNotice::SENT;
            $own = $i['state'] === self::FAILED ? 'FAILED' : 'BOUNCED';
            $l = array_search($i['notice'] === FailureNotice::FAILED ? 'NOTICE_FAILED' : $own . ($notified ? '_NOTIFIED' : ''), $rank, true);
            $worst = $worst === null || $l < $worst ? $l : $worst;
            $tokens[$i['state']] = true;
            $tokens[$notified ? 'notified' : 'not-notified'] = true;
            $line = Text::sprintf($i['state'] === self::FAILED ? 'COM_REGFORMS_EMAIL_LINE_FAILED' : 'COM_REGFORMS_EMAIL_LINE_BOUNCED',
                $i['address'] !== '' ? $i['address'] : Text::_('COM_REGFORMS_EMAIL_A_REPORT'), $time($i['when']));
            $lines[] = $line . ($i['reason'] !== '' ? ' (' . $i['reason'] . ')' : '') . ' · ' . self::noticeText($i['notice'], $i['kind']);
        }

        return ['label' => Text::_('COM_REGFORMS_EMAIL_CHIP_' . $rank[$worst]), 'tone' => str_ends_with($rank[$worst], '_NOTIFIED') ? 'pending' : 'error',
            'title' => implode("\n", $lines), 'tokens' => array_keys($tokens)];
    }

    /** What became of an item's notice, in words */
    public static function noticeText(?string $notice, string $kind = EmailLog::KIND_FIELD): string
    {
        return match ($notice) {
            FailureNotice::SENT => Text::_('COM_REGFORMS_EMAIL_NOTICE_SENT'),
            FailureNotice::FAILED => Text::_('COM_REGFORMS_EMAIL_NOTICE_FAILED'),
            FailureNotice::OFF => Text::_('COM_REGFORMS_EMAIL_NOTICE_OFF'),
            FailureNotice::NO_RECIPIENT => Text::_('COM_REGFORMS_EMAIL_NOTICE_NO_ADDRESS'),
            FailureNotice::TOO_OLD => Text::_('COM_REGFORMS_EMAIL_NOTICE_TOO_OLD'),
            FailureNotice::NO_TEMPLATE => Text::_('COM_REGFORMS_EMAIL_NOTICE_NO_TEMPLATE'),
            FailureNotice::DUPLICATE => Text::_('COM_REGFORMS_EMAIL_NOTICE_DUPLICATE'),
            default => match ($kind) {
                EmailLog::KIND_FIXED, EmailLog::KIND_TOURNAMENT => Text::_('COM_REGFORMS_EMAIL_NOTICE_TOURNAMENT'),
                self::KIND_REPORT => Text::_('COM_REGFORMS_EMAIL_NOTICE_REPORT'),
                default => Text::_('COM_REGFORMS_EMAIL_NOTICE_NONE'),
            },
        };
    }

    /** The logged sends matching $where (a condition on alias l), oldest first */
    private function logs(string $where): array
    {
        $db = $this->db;

        return array_map(fn ($r) => ['id' => (int) $r->id, 'submission_id' => (int) $r->submission_id] + (array) $r, $db->setQuery($db->getQuery(true)
            ->select(['l.id', 'l.submission_id', 'l.source', 'l.status', 'l.notice', 'l.sent_at', 'l.subject', 'l.error', 'l.recipients'])
            ->from($db->quoteName('#__regforms_email_log', 'l'))
            ->where($where)
            ->order($db->quoteName('l.id')))->loadObjectList() ?: []);
    }

    /** @return array{0: array<int, list<array>>, 1: array<int, list<array>>} recipients and bounces by log id */
    private function details(array $logs): array
    {
        $db = $this->db;
        $recipients = [];
        $bounces = [];
        foreach (array_chunk(array_column($logs, 'id'), 1000) as $chunk) {
            $in = implode(',', $chunk);
            foreach ($db->setQuery('SELECT id, log_id, address, kind, field_id FROM #__regforms_email_log_recipients WHERE log_id IN (' . $in . ') ORDER BY id')
                ->loadObjectList() ?: [] as $r) {
                $recipients[(int) $r->log_id][] = ['id' => (int) $r->id, 'address' => (string) $r->address, 'kind' => (string) $r->kind,
                    'field_id' => $r->field_id !== null ? (int) $r->field_id : null];
            }
            foreach ($db->setQuery('SELECT id, log_id, recipient_id, address, kind, reason, notice, COALESCE(arrived_at, created) AS ' . $db->quoteName('when')
                . ' FROM #__regforms_email_bounces WHERE log_id IN (' . $in . ') ORDER BY id')->loadObjectList() ?: [] as $b) {
                $bounces[(int) $b->log_id][] = ['id' => (int) $b->id, 'recipient_id' => $b->recipient_id !== null ? (int) $b->recipient_id : null,
                    'address' => (string) $b->address, 'kind' => (string) $b->kind, 'reason' => (string) $b->reason, 'notice' => $b->notice, 'when' => (string) $b->when];
            }
        }

        return [$recipients, $bounces];
    }

    /**
     * Drop the items whose question no longer holds the address (the family corrected it, or the question is gone):
     * read now through Answers, from the entry or the entry above it whose form has the question.
     *
     * @param array<int, list<array>> $entries
     * @return array<int, list<array>>
     */
    private function stillHeld(array $entries): array
    {
        $fieldOf = [];
        foreach ($entries as $entry => $items) {
            foreach ($items as $i) {
                if ($i['kind'] === EmailLog::KIND_FIELD) {
                    $fieldOf[$entry] = true;
                }
            }
        }
        if (!$fieldOf) {
            return $entries;
        }
        $chains = $this->chains(array_keys($fieldOf));
        $answers = (new Answers($this->db))->of(array_values(array_unique(array_merge(...array_values($chains)))));
        foreach ($entries as $entry => $items) {
            $entries[$entry] = array_values(array_filter($items, function ($i) use ($entry, $chains, $answers) {
                if ($i['kind'] !== EmailLog::KIND_FIELD) {
                    return true;
                }
                if ($i['field_id'] === null) {
                    return false;
                }
                foreach ($chains[$entry] ?? [$entry] as $id) {
                    if (array_key_exists($i['field_id'], $answers[$id] ?? [])) {
                        return strtolower(trim((string) $answers[$id][$i['field_id']])) === $i['key'];
                    }
                }

                return false;
            }));
        }

        return array_filter($entries);
    }

    /** @return array<int, list<int>> each entry with the entries above it, nearest first */
    private function chains(array $entryIds): array
    {
        $db = $this->db;
        $parent = [];
        $todo = $entryIds;
        while ($todo) {
            $rows = $db->setQuery('SELECT id, parent_submission_id FROM #__regforms_submissions WHERE id IN (' . implode(',', array_map('intval', $todo)) . ')')
                ->loadObjectList() ?: [];
            $todo = [];
            foreach ($rows as $r) {
                $parent[(int) $r->id] = (int) $r->parent_submission_id;
                if ($r->parent_submission_id && !isset($parent[(int) $r->parent_submission_id])) {
                    $todo[] = (int) $r->parent_submission_id;
                }
            }
            $todo = array_values(array_unique($todo));
        }
        $chains = [];
        foreach ($entryIds as $entry) {
            for ($id = $entry, $chain = []; $id && !in_array($id, $chain, true); $id = $parent[$id] ?? 0) {
                $chain[] = $id;
            }
            $chains[$entry] = $chain;
        }

        return $chains;
    }
}
