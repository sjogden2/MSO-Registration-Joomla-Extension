<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/**
 * The email log (plan Phase 7, U8): one row per send attempt of a template for an entry. Written only from
 * EmailService; read by the Submissions page (flags, the Emails dialog), the reminders page and the hourly limit.
 * Docs: tech_docs/EMAIL_SYSTEM.md "Email log".
 */
final class EmailLog
{
    public const SOURCES = ['submit', 'edit', 'resend', 'reminder'];

    /** How each source reads in the Emails dialog */
    public const SOURCE_LABELS = [
        'submit' => 'Submitted',
        'edit' => 'Edited',
        'resend' => 'Resend (summary page)',
        'reminder' => 'Reminder',
    ];

    public function __construct(private DatabaseInterface $db)
    {
    }

    /** Where a recipient address came from (`#__regforms_email_log_recipients.kind`) */
    public const KIND_FIELD = 'field';
    public const KIND_FIXED = 'fixed';
    public const KIND_TOURNAMENT = 'tournament';

    /**
     * Record one attempt and one row per address it went to. Never throws: a log failure must not turn a sent email
     * into an error for the family.
     *
     * @param list<array{address: string, kind: string, bcc: bool, field_id?: ?int}> $recipients To and BCC, To first; an
     *        address that repeats in another case is listed once (the mailer sends it once), the first one kept
     * @param ?string $messageId the Message-ID header, with or without <>
     */
    public function record(int $tournamentId, int $submissionId, ?int $templateId, string $source, string $subject,
        array $recipients, string $status, ?string $error = null, ?string $messageId = null): void
    {
        try {
            $userId = 0;
            try {
                $userId = (int) (Factory::getApplication()->getIdentity()->id ?? 0);
            } catch (\Throwable) {
                // no application (CLI)
            }
            $unique = [];
            foreach ($recipients as $r) {
                $unique[strtolower($r['address'])] ??= $r;
            }
            $to = array_column(array_filter($unique, fn ($r) => empty($r['bcc'])), 'address');
            $messageId = trim((string) $messageId, " \t<>");
            $row = (object) [
                'tournament_id' => $tournamentId,
                'submission_id' => $submissionId,
                'template_id' => $templateId ?: null,
                'source' => $source,
                'subject' => mb_substr($subject, 0, 500),
                'recipients' => implode(', ', $to),
                'status' => $status,
                'error' => $error !== null ? mb_substr($error, 0, 500) : null,
                'user_id' => $userId ?: null,
                'sent_at' => gmdate('Y-m-d H:i:s'),
                'message_id' => $messageId !== '' ? mb_substr($messageId, 0, 255) : null,
            ];
            $this->db->insertObject('#__regforms_email_log', $row, 'id');
            if ($unique) {
                $db = $this->db;
                $query = $db->getQuery(true)
                    ->insert($db->quoteName('#__regforms_email_log_recipients'))
                    ->columns($db->quoteName(['log_id', 'address', 'kind', 'bcc', 'field_id']));
                foreach ($unique as $r) {
                    $fieldId = (int) ($r['field_id'] ?? 0);
                    $query->values(implode(',', [(int) $row->id, $db->quote($r['address']), $db->quote($r['kind']), empty($r['bcc']) ? 0 : 1,
                        $fieldId ?: 'NULL']));
                }
                $db->setQuery($query)->execute();
            }
        } catch (\Throwable $e) {
            ErrorLog::error('Email log write failed for submission ' . $submissionId, $e);
        }
    }

    /**
     * Per entry: number of logged attempts and the status of the last one.
     *
     * @param int[] $submissionIds
     * @return array<int, array{count: int, last: string}>
     */
    public function summary(array $submissionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $submissionIds))));
        if (!$ids) {
            return [];
        }
        $db = $this->db;
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $list = implode(',', $chunk);
            $rows = $db->setQuery(
                'SELECT l.submission_id, c.n, l.status FROM #__regforms_email_log l'
                . ' JOIN (SELECT submission_id, COUNT(*) AS n, MAX(id) AS last_id FROM #__regforms_email_log'
                . ' WHERE submission_id IN (' . $list . ') GROUP BY submission_id) c ON c.last_id = l.id'
            )->loadObjectList() ?: [];
            foreach ($rows as $r) {
                $out[(int) $r->submission_id] = ['count' => (int) $r->n, 'last' => (string) $r->status];
            }
        }

        return $out;
    }

    /**
     * Entries of a tournament whose last logged attempt failed.
     *
     * @return int[]
     */
    public function lastFailed(int $tournamentId): array
    {
        return array_map('intval', $this->db->setQuery(
            'SELECT l.submission_id FROM #__regforms_email_log l'
            . ' JOIN (SELECT MAX(id) AS last_id FROM #__regforms_email_log WHERE tournament_id = ' . $tournamentId
            . ' GROUP BY submission_id) c ON c.last_id = l.id WHERE l.status = ' . $this->db->quote('failed')
        )->loadColumn() ?: []);
    }

    /**
     * When each entry was last sent a reminder (status sent), UTC.
     *
     * @param int[] $submissionIds
     * @return array<int, string>
     */
    public function lastReminded(array $submissionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $submissionIds))));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = $this->db->setQuery(
                'SELECT submission_id, MAX(sent_at) AS at FROM #__regforms_email_log WHERE source = ' . $this->db->quote('reminder')
                . ' AND status = ' . $this->db->quote('sent') . ' AND submission_id IN (' . implode(',', $chunk) . ') GROUP BY submission_id'
            )->loadObjectList() ?: [];
            foreach ($rows as $r) {
                $out[(int) $r->submission_id] = (string) $r->at;
            }
        }

        return $out;
    }

    /** Emails sent site-wide since $since (UTC), and the oldest of them: the hourly limit's count */
    public function sentSince(string $since): array
    {
        $row = $this->db->setQuery(
            'SELECT COUNT(*) AS n, MIN(sent_at) AS oldest FROM #__regforms_email_log WHERE status = ' . $this->db->quote('sent')
            . ' AND sent_at >= ' . $this->db->quote($since)
        )->loadObject();

        return ['count' => (int) ($row->n ?? 0), 'oldest' => $row->oldest ?? null];
    }

    /**
     * An entry's log, newest first: when, how, subject, to, result, error, by.
     */
    public function forEntry(int $submissionId): array
    {
        $db = $this->db;
        $rows = $db->setQuery($db->getQuery(true)
            ->select('l.sent_at, l.source, l.subject, l.recipients, l.status, l.error, l.user_id, u.name AS user_name')
            ->from($db->quoteName('#__regforms_email_log', 'l'))
            ->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('l.user_id'))
            ->where($db->quoteName('l.submission_id') . ' = ' . $submissionId)
            ->order($db->quoteName('l.id') . ' DESC'))->loadObjectList() ?: [];

        return array_map(fn ($r) => [
            'when' => $r->sent_at,
            'how' => self::SOURCE_LABELS[$r->source] ?? $r->source,
            'subject' => $r->subject,
            'to' => $r->recipients,
            'status' => $r->status,
            'error' => $r->error,
            'by' => $r->user_id ? ($r->user_name ?? 'User #' . (int) $r->user_id) : null,
        ], $rows);
    }
}
