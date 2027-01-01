<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/**
 * The email log (plan Phase 7, U8): one row per send attempt of a template for an entry. Written only from
 * EmailService; read by the Submissions page (flags, the Emails dialog), the reminders page and the hourly limit.
 * Docs: tech_docs/EMAIL_SYSTEM.md "Email log".
 */
final class EmailLog
{
    public const SOURCES = ['submit', 'edit', 'resend', 'reminder', 'notice'];

    /** A failure notice (FailureNotice): counted, but never the entry's last email (summary(), EmailState) */
    public const NOTICE = 'notice';

    /** How each source reads in the Emails dialog: language keys */
    public const SOURCE_LABELS = [
        'submit' => 'COM_REGFORMS_EMAIL_SOURCE_SUBMIT',
        'edit' => 'COM_REGFORMS_EMAIL_SOURCE_EDIT',
        'resend' => 'COM_REGFORMS_EMAIL_SOURCE_RESEND',
        'reminder' => 'COM_REGFORMS_EMAIL_SOURCE_REMINDER',
        'notice' => 'COM_REGFORMS_EMAIL_SOURCE_NOTICE',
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
     * @param ?int $noticeFor a failure notice: the log row of the send it is about
     * @return int the log row's id; 0 when it could not be written
     */
    public function record(int $tournamentId, int $submissionId, ?int $templateId, string $source, string $subject,
        array $recipients, string $status, ?string $error = null, ?string $messageId = null, ?int $noticeFor = null): int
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
                'notice_for' => $noticeFor ?: null,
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

            return (int) $row->id;
        } catch (\Throwable $e) {
            ErrorLog::error('Email log write failed for submission ' . $submissionId, $e);

            return 0;
        }
    }

    /** What became of a failed send's notice (FailureNotice); never throws */
    public function setNotice(int $logId, string $notice): void
    {
        try {
            $db = $this->db;
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_email_log'))
                ->set($db->quoteName('notice') . ' = ' . $db->quote($notice))
                ->where($db->quoteName('id') . ' = ' . $logId))->execute();
        } catch (\Throwable $e) {
            ErrorLog::error('Email log: could not record the notice of row ' . $logId, $e);
        }
    }

    /**
     * Per entry: number of logged attempts (failure notices included) and the status of its last own email (notices left out).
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
            // Every row counts (the Emails dialog lists notices too); the last status is the entry's own last email
            $rows = $db->setQuery(
                'SELECT l.submission_id, c.n, l.status FROM #__regforms_email_log l'
                . ' JOIN (SELECT submission_id, COUNT(*) AS n, MAX(CASE WHEN source <> ' . $db->quote(self::NOTICE) . ' THEN id END) AS last_id'
                . ' FROM #__regforms_email_log WHERE submission_id IN (' . $list . ') GROUP BY submission_id) c ON c.last_id = l.id'
            )->loadObjectList() ?: [];
            foreach ($rows as $r) {
                $out[(int) $r->submission_id] = ['count' => (int) $r->n, 'last' => (string) $r->status];
            }
        }

        return $out;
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
     * An entry's log, newest first: when, how, subject, to, result, error, by; per address (1.36.0 on) To or BCC, where
     * it came from and its bounce; a failed send's notice; reports that name no address of the email; for a notice,
     * the email it is about.
     */
    public function forEntry(int $submissionId): array
    {
        $db = $this->db;
        $rows = $db->setQuery($db->getQuery(true)
            ->select('l.id, l.sent_at, l.source, l.subject, l.recipients, l.status, l.error, l.notice, l.user_id, u.name AS user_name, a.subject AS about')
            ->from($db->quoteName('#__regforms_email_log', 'l'))
            ->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('l.user_id'))
            ->join('LEFT', $db->quoteName('#__regforms_email_log', 'a') . ' ON ' . $db->quoteName('a.id') . ' = ' . $db->quoteName('l.notice_for'))
            ->where($db->quoteName('l.submission_id') . ' = ' . $submissionId)
            ->order($db->quoteName('l.id') . ' DESC'))->loadObjectList() ?: [];
        $addresses = [];
        $reports = [];
        if ($rows) {
            $in = implode(',', array_map(fn ($r) => (int) $r->id, $rows));
            $bounceOf = [];
            foreach ($db->setQuery('SELECT recipient_id, log_id, address, kind, status, reason, notice, COALESCE(arrived_at, created) AS ' . $db->quoteName('when')
                . ' FROM #__regforms_email_bounces WHERE log_id IN (' . $in . ') ORDER BY id')->loadObjectList() ?: [] as $b) {
                if ($b->recipient_id === null) {
                    $reports[(int) $b->log_id][] = ['address' => (string) $b->address, 'reason' => (string) $b->reason, 'when' => (string) $b->when];
                } else {
                    // The first report of an address holds its notice
                    $bounceOf[(int) $b->recipient_id] ??= $b;
                }
            }
            foreach ($db->setQuery('SELECT id, log_id, address, kind, bcc FROM #__regforms_email_log_recipients WHERE log_id IN (' . $in . ') ORDER BY id')
                ->loadObjectList() ?: [] as $a) {
                $b = $bounceOf[(int) $a->id] ?? null;
                $addresses[(int) $a->log_id][] = ['address' => (string) $a->address, 'bcc' => (bool) $a->bcc, 'kind' => (string) $a->kind,
                    'bounce' => $b === null ? null : ['reason' => (string) $b->reason, 'status' => $b->status, 'when' => (string) $b->when,
                        'notice' => EmailState::noticeText($b->notice, (string) $a->kind), 'notified' => $b->notice === FailureNotice::SENT]];
            }
        }

        return array_map(fn ($r) => [
            'when' => $r->sent_at,
            'how' => isset(self::SOURCE_LABELS[$r->source]) ? Text::_(self::SOURCE_LABELS[$r->source]) : $r->source,
            'subject' => $r->subject,
            'about' => $r->source === self::NOTICE ? $r->about : null,
            'to' => $r->recipients,
            'addresses' => $addresses[(int) $r->id] ?? [],
            'reports' => $reports[(int) $r->id] ?? [],
            'status' => $r->status,
            'error' => $r->error,
            'notice' => $r->status === 'failed' && $r->source !== self::NOTICE ? EmailState::noticeText($r->notice) : null,
            'by' => $r->user_id ? ($r->user_name ?? 'User #' . (int) $r->user_id) : null,
        ], $rows);
    }
}
