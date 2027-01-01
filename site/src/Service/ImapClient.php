<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Exception\ImapException;

/**
 * A read-only IMAP client over TLS for the bounce mailbox (plan Phase 12). Pure PHP: the host has no `imap` extension
 * and PHP 8.4 dropped it from core. It sends only these commands: LOGIN, EXAMINE (the folder opens read-only), UID
 * SEARCH, UID FETCH with BODY.PEEK (nothing is marked read), LOGOUT. Nothing is ever deleted, moved or flagged.
 * Joomla-free apart from its messages (Text); tech_docs/EMAIL_SYSTEM.md "Bounces".
 *
 * Errors are ImapException with a message for the admin; the password never appears in one.
 */
final class ImapClient
{
    /** UIDs per FETCH command */
    private const BATCH = 100;

    /** @var resource|null */
    private $stream = null;
    private int $tag = 0;

    /**
     * @param array $ssl extra stream context `ssl` options (tests: a CA file for the fake server). Peer verification
     *                   is on and cannot be turned off here.
     */
    public function __construct(private string $host, private int $port = 993, private int $timeout = 20, private array $ssl = [])
    {
    }

    public function connect(): void
    {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host,
            'SNI_enabled' => true] + array_diff_key($this->ssl, ['verify_peer' => 1, 'verify_peer_name' => 1, 'allow_self_signed' => 1])]);
        // PHP reports a failed TLS handshake as several warnings (the certificate one first): keep them all
        $error = '';
        set_error_handler(function (int $no, string $message) use (&$error) {
            $error .= $message . "\n";
            return true;
        });
        try {
            $stream = stream_socket_client('ssl://' . $this->host . ':' . $this->port, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        } finally {
            restore_error_handler();
        }
        if (!$stream) {
            $why = str_contains($error, 'certificate') ? Text::_('COM_REGFORMS_IMAP_BAD_CERT')
                : trim($errstr !== '' && $errstr !== 'Unknown error' ? $errstr : (string) preg_replace('/^.*?\):\s*/', '', strtok($error, "\n")));
            throw new ImapException(Text::sprintf('COM_REGFORMS_IMAP_NO_CONNECT', $this->host, $this->port, $why !== '' ? $why : Text::_('COM_REGFORMS_IMAP_NO_ANSWER')));
        }
        stream_set_timeout($stream, $this->timeout);
        $this->stream = $stream;
        $greeting = $this->line();
        if (!preg_match('/^\* (OK|PREAUTH)\b/i', $greeting)) {
            $this->close();
            throw new ImapException(Text::sprintf('COM_REGFORMS_IMAP_NOT_IMAP', $this->host, self::clip($greeting)));
        }
    }

    public function login(string $user, string $password): void
    {
        foreach ([$user, $password] as $value) {
            if (preg_match('/[^\x20-\x7e]/', $value)) {
                throw new ImapException(Text::_('COM_REGFORMS_IMAP_LOGIN_ASCII'));
            }
        }
        [$status, , $text] = $this->command('LOGIN ' . self::quote($user) . ' ' . self::quote($password), true);
        if ($status !== 'OK') {
            throw new ImapException(Text::sprintf('COM_REGFORMS_IMAP_LOGIN_REFUSED', $this->host, self::clip($text)));
        }
    }

    /**
     * Open a folder read-only.
     *
     * @return array{uidValidity: int, uidNext: ?int, exists: int}
     */
    public function examine(string $folder): array
    {
        if ($folder === '' || preg_match('/[^\x20-\x7e]/', $folder)) {
            throw new ImapException(Text::_('COM_REGFORMS_IMAP_FOLDER_ASCII'));
        }
        [$status, $untagged, $text] = $this->command('EXAMINE ' . self::quote($folder));
        if ($status !== 'OK') {
            throw new ImapException(Text::sprintf('COM_REGFORMS_IMAP_NO_FOLDER', $folder, self::clip($text)));
        }
        $out = ['uidValidity' => 0, 'uidNext' => null, 'exists' => 0];
        foreach ($untagged as [$line]) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $line, $m)) {
                $out['uidValidity'] = (int) $m[1];
            } elseif (preg_match('/\[UIDNEXT (\d+)\]/i', $line, $m)) {
                $out['uidNext'] = (int) $m[1];
            } elseif (preg_match('/^\* (\d+) EXISTS/i', $line, $m)) {
                $out['exists'] = (int) $m[1];
            }
        }
        if ($out['uidValidity'] === 0) {
            throw new ImapException(Text::_('COM_REGFORMS_IMAP_NO_UIDVALIDITY'));
        }

        return $out;
    }

    /** @return int[] the UIDs from $fromUid on, ascending (n:* also returns the last message when it is below n; dropped) */
    public function uidsFrom(int $fromUid): array
    {
        $fromUid = max(1, $fromUid);

        return array_values(array_filter($this->search('UID ' . $fromUid . ':*'), fn ($uid) => $uid >= $fromUid));
    }

    /** @return int[] the UIDs of messages that arrived on or after a day (Y-m-d), ascending */
    public function uidsSince(string $day): array
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if (!$time) {
            throw new \InvalidArgumentException('Not a date: ' . $day);
        }

        return $this->search('SINCE ' . $time->format('j-M-Y'));
    }

    /**
     * The header block, size and arrival time of each message, without marking them read. The arrival time is the
     * server's own (INTERNALDATE: when the mailbox received it), in UTC as Y-m-d H:i:s; null when the server gives none.
     *
     * @param int[] $uids
     * @return array<int, array{header: string, size: int, arrived: ?string}> by UID
     */
    public function headers(array $uids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $uids))), self::BATCH) as $chunk) {
            foreach ($this->fetch($chunk, 'INTERNALDATE RFC822.SIZE BODY.PEEK[HEADER]') as $uid => $item) {
                $out[$uid] = ['header' => $item['literal'], 'size' => $item['size'], 'arrived' => $item['arrived']];
            }
        }

        return $out;
    }

    /** A whole message, without marking it read; null when the server no longer has it */
    public function message(int $uid): ?string
    {
        return $this->fetch([$uid], 'BODY.PEEK[]')[$uid]['literal'] ?? null;
    }

    public function logout(): void
    {
        if ($this->stream) {
            try {
                $this->command('LOGOUT');
            } catch (ImapException) {
                // closing anyway
            }
        }
        $this->close();
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return int[] */
    private function search(string $criteria): array
    {
        [$status, $untagged, $text] = $this->command('UID SEARCH ' . $criteria);
        if ($status !== 'OK') {
            throw new ImapException(Text::sprintf('COM_REGFORMS_IMAP_SEARCH_FAILED', self::clip($text)));
        }
        $uids = [];
        foreach ($untagged as [$line]) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $line, $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) as $n) {
                    if (ctype_digit($n)) {
                        $uids[] = (int) $n;
                    }
                }
            }
        }
        sort($uids);

        return array_values(array_unique($uids));
    }

    /** @return array<int, array{literal: string, size: int}> */
    private function fetch(array $uids, string $items): array
    {
        if (!$uids) {
            return [];
        }
        [$status, $untagged, $text] = $this->command('UID FETCH ' . implode(',', $uids) . ' (' . $items . ')');
        if ($status !== 'OK') {
            throw new ImapException(Text::sprintf('COM_REGFORMS_IMAP_FETCH_FAILED', self::clip($text)));
        }
        $out = [];
        foreach ($untagged as [$line, $literals]) {
            if (preg_match('/^\* \d+ FETCH \(/i', $line) && preg_match('/\bUID (\d+)/i', $line, $m)) {
                $out[(int) $m[1]] = ['literal' => $literals[0] ?? '', 'size' => preg_match('/RFC822\.SIZE (\d+)/i', $line, $s) ? (int) $s[1] : 0,
                    'arrived' => preg_match('/INTERNALDATE "([^"]+)"/i', $line, $d) ? self::utc($d[1]) : null];
            }
        }

        return $out;
    }

    /**
     * Send a command and read up to its tagged answer.
     *
     * @return array{0: string, 1: list<array{0: string, 1: string[]}>, 2: string} [OK|NO|BAD, untagged [line, literals], text]
     */
    private function command(string $command, bool $secret = false): array
    {
        if (!$this->stream) {
            throw new ImapException(Text::_('COM_REGFORMS_IMAP_NOT_CONNECTED'));
        }
        $tag = 'A' . (++$this->tag);
        if (@fwrite($this->stream, $tag . ' ' . $command . "\r\n") === false) {
            throw new ImapException($secret ? Text::sprintf('COM_REGFORMS_IMAP_LOST', $this->host) : Text::sprintf('COM_REGFORMS_IMAP_LOST_SENDING', $this->host, strtok($command, ' ')));
        }
        $untagged = [];
        while (true) {
            $line = $this->line();
            $literals = [];
            // A line ending in {N} is followed by N bytes, then the rest of the line
            while (preg_match('/\{(\d+)\}$/', $line, $m)) {
                $literals[] = $this->bytes((int) $m[1]);
                $line = substr($line, 0, -strlen($m[0])) . "\0" . $this->line();
            }
            if (str_starts_with($line, $tag . ' ')) {
                $rest = substr($line, strlen($tag) + 1);
                $status = strtoupper(strtok($rest, ' '));

                return [$status, $untagged, trim(substr($rest, strlen($status)))];
            }
            if (str_starts_with($line, '* BYE') && !str_starts_with($command, 'LOGOUT')) {
                $this->close();
                throw new ImapException(Text::sprintf('COM_REGFORMS_IMAP_CLOSED_BY', $this->host, self::clip(substr($line, 5))));
            }
            $untagged[] = [$line, $literals];
        }
    }

    private function line(): string
    {
        $line = $this->stream ? fgets($this->stream) : false;
        if ($line === false) {
            $timedOut = $this->stream && (stream_get_meta_data($this->stream)['timed_out'] ?? false);
            $this->close();
            throw new ImapException($timedOut ? Text::sprintf('COM_REGFORMS_IMAP_TIMEOUT', $this->host, $this->timeout) : Text::sprintf('COM_REGFORMS_IMAP_CLOSED', $this->host));
        }

        return rtrim($line, "\r\n");
    }

    private function bytes(int $n): string
    {
        $data = '';
        while (strlen($data) < $n) {
            $chunk = $this->stream ? fread($this->stream, min(65536, $n - strlen($data))) : false;
            if ($chunk === false || $chunk === '') {
                $timedOut = $this->stream && (stream_get_meta_data($this->stream)['timed_out'] ?? false);
                $this->close();
                throw new ImapException($timedOut ? Text::sprintf('COM_REGFORMS_IMAP_TIMEOUT', $this->host, $this->timeout) : Text::sprintf('COM_REGFORMS_IMAP_CLOSED', $this->host));
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function close(): void
    {
        if ($this->stream) {
            @fclose($this->stream);
        }
        $this->stream = null;
    }

    /** An IMAP date-time (" 7-Jul-2026 02:44:25 -0700") in UTC as Y-m-d H:i:s, or null */
    private static function utc(string $imapDate): ?string
    {
        $time = \DateTimeImmutable::createFromFormat('j-M-Y H:i:s O', trim($imapDate));

        return $time ? $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;
    }

    private static function quote(string $value): string
    {
        return '"' . addcslashes($value, '"\\') . '"';
    }

    private static function clip(string $text): string
    {
        return mb_substr(trim($text), 0, 200);
    }
}
