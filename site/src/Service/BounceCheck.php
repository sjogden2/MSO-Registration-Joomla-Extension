<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Exception\ImapException;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

/**
 * Reads the bounce mailbox (Options → Bounce mailbox) and stores the bounces of this site's emails (plan Phase 12):
 * new messages since the last run, by IMAP UID; only delivery reports are downloaded, and a report is stored only when
 * it is about a logged send of a tournament that is not hidden (BounceMatch). Runs only while some tournament is not
 * hidden. A fresh bounce of an entry's address gets its template's failure notice (notify()). The mailbox is never changed
 * (ImapClient). tech_docs/EMAIL_SYSTEM.md "Bounces".
 */
final class BounceCheck
{
    public const OFF = 'off';
    public const IDLE = 'idle';
    public const BUSY = 'busy';
    public const OK = 'ok';
    public const ERROR = 'error';

    /** Headers fetched per request */
    private const BATCH = 100;
    /** A larger message is not downloaded (this site's emails and their reports are far smaller) */
    public const MAX_SIZE = 5000000;
    /** The first read of a folder starts this many days before the oldest send that can still match */
    private const FIRST_READ_MARGIN_DAYS = 1;

    public function __construct(private DatabaseInterface $db, private Registry $params, private int $budgetSeconds = 20)
    {
    }

    /**
     * @return array{status: string, message: string, counts: array<string, int|bool>}
     *         status: off (not switched on), idle (every tournament is hidden), busy (another run is reading),
     *         ok, error (message for the admin; never the password)
     */
    public function run(): array
    {
        $p = $this->params;
        if (!(int) $p->get('bounce_enabled', 0)) {
            return self::result(self::OFF, 'Reading bounces is off (Options → Bounce Mailbox).');
        }
        $settings = [
            'host' => trim((string) $p->get('bounce_host', 'imap.gmail.com')),
            'port' => (int) $p->get('bounce_port', 993) ?: 993,
            'user' => trim((string) $p->get('bounce_user', '')),
            'password' => (string) $p->get('bounce_password', ''),
            'folder' => trim((string) $p->get('bounce_folder', 'INBOX')) ?: 'INBOX',
        ];
        if ($settings['host'] === '' || $settings['user'] === '' || $settings['password'] === '') {
            return $this->failed('The bounce mailbox is not set up: Options → Bounce Mailbox needs the server, the user and its app password.');
        }
        if (!$this->anyTournamentShown()) {
            return self::result(self::IDLE, 'Every tournament is hidden: the bounce mailbox is not read.');
        }

        $db = $this->db;
        $lock = $db->quote(substr('regforms_' . $db->getPrefix() . 'bounces', 0, 64));
        if ((int) $db->setQuery('SELECT GET_LOCK(' . $lock . ', 0)')->loadResult() !== 1) {
            return self::result(self::BUSY, 'Another check is reading the bounce mailbox; this one stopped.');
        }
        try {
            return $this->read($settings);
        } catch (ImapException $e) {
            return $this->failed($e->getMessage());
        } catch (\Throwable $e) {
            return $this->failed('The bounce check failed (ref ' . ErrorLog::error('Bounce check failed', $e) . ').');
        } finally {
            try {
                $db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->execute();
            } catch (\Throwable $e) {
                ErrorLog::error('RELEASE_LOCK failed for ' . $lock, $e);
            }
        }
    }

    private function read(array $s): array
    {
        $deadline = microtime(true) + $this->budgetSeconds;
        $counts = ['read' => 0, 'reports' => 0, 'stored' => 0, 'already' => 0, 'delays' => 0, 'notOurs' => 0, 'hidden' => 0,
            'tooLarge' => 0, 'notified' => 0, 'noticeFailed' => 0, 'tooOld' => 0, 'firstRead' => false, 'more' => false];

        $client = new ImapClient($s['host'], $s['port'], 20);
        $client->connect();
        $client->login($s['user'], $s['password']);
        $box = $client->examine($s['folder']);

        // The position belongs to one folder of one mailbox and its UIDVALIDITY; otherwise read as for the first time
        $mailbox = strtolower($s['user']) . '@' . strtolower($s['host']) . ':' . $s['port'] . '/' . $s['folder'];
        $state = $this->state();
        $position = null;
        if ($state && $state->mailbox === $mailbox && (int) $state->uid_validity === $box['uidValidity'] && $state->last_uid !== null) {
            $position = (int) $state->last_uid;
            $uids = $client->uidsFrom($position + 1);
        } else {
            // First read: from the oldest send a report could still be about; older mail is never read
            $counts['firstRead'] = true;
            $oldest = $this->oldestMatchableSend();
            $uids = $oldest === null ? [] : $client->uidsSince(gmdate('Y-m-d', strtotime($oldest . ' UTC') - self::FIRST_READ_MARGIN_DAYS * 86400));
            if ($uids) {
                $position = min($uids) - 1;
            } else {
                // Nothing to read: start after what is there now
                $all = $box['uidNext'] !== null ? [] : $client->uidsFrom(1);
                $position = $box['uidNext'] !== null ? $box['uidNext'] - 1 : ($all ? max($all) : 0);
            }
        }

        foreach (array_chunk($uids, self::BATCH) as $chunk) {
            if (microtime(true) > $deadline) {
                $counts['more'] = true;
                break;
            }
            $headers = $client->headers($chunk);
            foreach ($chunk as $uid) {
                if (microtime(true) > $deadline) {
                    $counts['more'] = true;
                    break 2;
                }
                $h = $headers[$uid] ?? null;
                if ($h !== null && BounceReport::isCandidate($h['header'])) {
                    if ($h['size'] > self::MAX_SIZE) {
                        $counts['tooLarge']++;
                    } elseif (($raw = $client->message($uid)) !== null) {
                        $this->handle($raw, $h['arrived'], $counts);
                    }
                }
                $counts['read']++;
                $position = max($position, $uid);
            }
            $this->savePosition($mailbox, $box['uidValidity'], $position);
        }
        $client->logout();
        $position = max(0, $position);

        $message = self::summary($counts);
        $this->saveRun($mailbox, $box['uidValidity'], $position, $counts, null);

        return self::result(self::OK, $message, $counts);
    }

    /**
     * One downloaded report: matched and stored (BounceMatch), or counted. $arrived: when the mailbox received it (UTC),
     * the time the notification's 48-hour window starts from (tech_docs/EMAIL_SYSTEM.md "Bounces").
     */
    private function handle(string $raw, ?string $arrived, array &$counts): void
    {
        $report = BounceReport::parse($raw);
        if ($report === null) {
            return;
        }
        $counts['reports']++;
        $send = $report['kind'] === 'delay' || $report['messageId'] === null ? null : $this->send($report['messageId']);
        $plan = BounceMatch::rows($report, $send);
        match ($plan['outcome']) {
            BounceMatch::DELAY => $counts['delays']++,
            BounceMatch::NOT_OURS => $counts['notOurs']++,
            BounceMatch::HIDDEN => $counts['hidden']++,
            default => null,
        };
        if (!$plan['rows']) {
            return;
        }

        $key = hash('sha256', BounceReport::reportId(preg_split('/\r?\n\r?\n/', $raw, 2)[0]) ?? $raw);
        $now = gmdate('Y-m-d H:i:s');
        $db = $this->db;
        foreach ($plan['rows'] as $row) {
            // INSERT IGNORE: a report read again (first read after a UIDVALIDITY change) is not stored twice
            $db->setQuery('INSERT IGNORE INTO ' . $db->quoteName('#__regforms_email_bounces')
                . ' (' . implode(', ', $db->quoteName(['log_id', 'recipient_id', 'address', 'kind', 'status', 'reason', 'report_key', 'arrived_at', 'created'])) . ')'
                . ' VALUES (' . implode(', ', [
                    (int) $row['log_id'], $row['recipient_id'] !== null ? (int) $row['recipient_id'] : 'NULL',
                    $db->quote(mb_substr($row['address'], 0, 254)), $db->quote($row['kind']),
                    $row['status'] !== null ? $db->quote($row['status']) : 'NULL', $db->quote(mb_substr($row['reason'], 0, 500)),
                    $db->quote($key), $arrived !== null ? $db->quote($arrived) : 'NULL', $db->quote($now),
                ]) . ')')->execute();
            if ($db->getAffectedRows() > 0) {
                $counts['stored']++;
                $this->notify((int) $db->insertid(), $row, $send, $arrived, $now, $counts);
            } else {
                $counts['already']++;
            }
        }
    }

    /**
     * A stored bounce's failure notice (the template's Failures and bounces section), and what became of it on the
     * bounce row. Only for an address a recipient question gave (the entry's), only when the bounce is fresh
     * (FailureNotice::fresh: read within 48 hours of arriving), never for a notice's own bounce, once per address of
     * a send. Fixed and tournament BCC addresses are the tournament's: never notified.
     */
    private function notify(int $bounceId, array $row, array $send, ?string $arrived, string $now, array &$counts): void
    {
        $kind = $row['recipient_id'] !== null ? ($send['kinds'][(int) $row['recipient_id']] ?? '') : '';
        if ($row['kind'] !== 'failure' || $kind !== EmailLog::KIND_FIELD || $send['source'] === EmailLog::NOTICE) {
            return;
        }
        $db = $this->db;
        if (!FailureNotice::fresh($arrived, $now)) {
            $notice = FailureNotice::TOO_OLD;
            $counts['tooOld']++;
        } elseif ((int) $db->setQuery($db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_email_bounces'))
            ->where($db->quoteName('recipient_id') . ' = ' . (int) $row['recipient_id'])
            ->where($db->quoteName('id') . ' <> ' . $bounceId))->loadResult() > 0) {
            $notice = FailureNotice::DUPLICATE;
        } else {
            $notice = (new EmailService($db))->noticeForBounce((int) $row['log_id'], $row['address'], $row['reason'], (string) $arrived);
            $notice === FailureNotice::SENT ? $counts['notified']++ : ($notice === FailureNotice::FAILED ? $counts['noticeFailed']++ : null);
        }
        $db->setQuery($db->getQuery(true)
            ->update($db->quoteName('#__regforms_email_bounces'))
            ->set($db->quoteName('notice') . ' = ' . $db->quote($notice))
            ->where($db->quoteName('id') . ' = ' . $bounceId))->execute();
    }

    /** The logged send a Message-ID names (the latest, should two share it), with its recipients; null when none */
    private function send(string $messageId): ?array
    {
        $db = $this->db;
        $log = $db->setQuery($db->getQuery(true)
            ->select(['l.id', 'l.source', 't.status'])
            ->from($db->quoteName('#__regforms_email_log', 'l'))
            ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('l.tournament_id'))
            ->where($db->quoteName('l.message_id') . ' = ' . $db->quote($messageId))
            ->order($db->quoteName('l.id') . ' DESC'), 0, 1)->loadObject();
        if (!$log) {
            return null;
        }
        $recipients = $db->setQuery($db->getQuery(true)
            ->select(['id', 'address', 'kind'])
            ->from($db->quoteName('#__regforms_email_log_recipients'))
            ->where($db->quoteName('log_id') . ' = ' . (int) $log->id)
            ->order($db->quoteName('id')))->loadAssocList() ?: [];

        return ['log_id' => (int) $log->id, 'hidden' => $log->status === 'hidden', 'source' => (string) $log->source,
            'kinds' => array_column($recipients, 'kind', 'id'),
            'recipients' => array_map(fn ($r) => ['id' => (int) $r['id'], 'address' => (string) $r['address']], $recipients)];
    }

    private function anyTournamentShown(): bool
    {
        $db = $this->db;

        return (int) $db->setQuery($db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('status') . ' <> ' . $db->quote('hidden')))->loadResult() > 0;
    }

    /** When the oldest send that a report could still match went out (UTC), or null: a logged Message-ID, not hidden */
    private function oldestMatchableSend(): ?string
    {
        $db = $this->db;
        $oldest = $db->setQuery($db->getQuery(true)
            ->select('MIN(' . $db->quoteName('l.sent_at') . ')')
            ->from($db->quoteName('#__regforms_email_log', 'l'))
            ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('l.tournament_id'))
            ->where($db->quoteName('l.message_id') . ' IS NOT NULL')
            ->where($db->quoteName('t.status') . ' <> ' . $db->quote('hidden')))->loadResult();

        return $oldest ? (string) $oldest : null;
    }

    /** The last run (bounce_mailbox row: last_run, last_ok, last_error, last_result), or null before the first */
    public function lastRun(): ?object
    {
        return $this->state();
    }

    private function state(): ?object
    {
        $db = $this->db;

        return $db->setQuery($db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_bounce_mailbox'))
            ->where($db->quoteName('id') . ' = 1'))->loadObject() ?: null;
    }

    private function savePosition(string $mailbox, int $uidValidity, int $position): void
    {
        $this->upsert(['mailbox' => $mailbox, 'uid_validity' => $uidValidity, 'last_uid' => $position]);
    }

    private function saveRun(string $mailbox, int $uidValidity, int $position, array $counts, ?string $error): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->upsert(['mailbox' => $mailbox, 'uid_validity' => $uidValidity, 'last_uid' => $position, 'last_run' => $now, 'last_ok' => $now,
            'last_result' => json_encode($counts), 'last_error' => $error]);
    }

    /** A run that could not read the mailbox: recorded (the position stays), and said */
    private function failed(string $message): array
    {
        try {
            $this->upsert(['last_run' => gmdate('Y-m-d H:i:s'), 'last_error' => mb_substr($message, 0, 500)]);
        } catch (\Throwable $e) {
            ErrorLog::error('Bounce check: could not record the failure', $e);
        }

        return self::result(self::ERROR, $message);
    }

    /** Write columns of the one state row (id 1), creating it */
    private function upsert(array $columns): void
    {
        $db = $this->db;
        $values = [];
        foreach ($columns as $c => $v) {
            $values[$c] = $v === null ? 'NULL' : (is_int($v) ? (string) $v : $db->quote((string) $v));
        }
        $db->setQuery('INSERT INTO ' . $db->quoteName('#__regforms_bounce_mailbox')
            . ' (' . implode(', ', $db->quoteName(['id', ...array_keys($values)])) . ') VALUES (1, ' . implode(', ', $values) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn ($c) => $db->quoteName($c) . ' = VALUES(' . $db->quoteName($c) . ')', array_keys($values))))->execute();
    }

    private static function result(string $status, string $message, array $counts = []): array
    {
        return ['status' => $status, 'message' => $message, 'counts' => $counts];
    }

    /** What a run found, in one sentence */
    public static function summary(array $c): string
    {
        $n = fn (int $count, string $one, string $many) => $count . ' ' . ($count === 1 ? $one : $many);
        $parts = [$n($c['stored'], 'bounce stored', 'bounces stored')];
        if ($c['already']) {
            $parts[] = $n($c['already'], 'already stored', 'already stored');
        }
        if ($c['delays']) {
            $parts[] = $n($c['delays'], 'delay notice ignored', 'delay notices ignored');
        }
        if ($c['notOurs']) {
            $parts[] = $n($c['notOurs'], 'report about other mail', 'reports about other mail');
        }
        if ($c['hidden']) {
            $parts[] = $n($c['hidden'], 'report about a hidden tournament', 'reports about hidden tournaments');
        }
        if ($c['notified'] ?? 0) {
            $parts[] = $n($c['notified'], 'notice sent', 'notices sent');
        }
        if ($c['noticeFailed'] ?? 0) {
            $parts[] = $n($c['noticeFailed'], 'notice could not be sent', 'notices could not be sent');
        }
        if ($c['tooOld'] ?? 0) {
            $parts[] = $n($c['tooOld'], 'bounce too old to notify', 'bounces too old to notify');
        }
        if ($c['tooLarge']) {
            $parts[] = $n($c['tooLarge'], 'message too large to read', 'messages too large to read');
        }

        return 'Read ' . $n($c['read'], 'message', 'messages') . ' (' . $n($c['reports'], 'delivery report', 'delivery reports') . '): '
            . implode(', ', $parts) . '.' . ($c['firstRead'] ? ' First read of this mailbox folder.' : '')
            . ($c['more'] ? ' More to read: the next run continues.' : '');
    }
}
