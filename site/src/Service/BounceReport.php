<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * Reads a delivery report (a bounce) from the bounce mailbox (plan Phase 12). Joomla-free, no mail extension: a
 * small MIME reader for the shapes bounces come in (tech_docs/EMAIL_SYSTEM.md, "Bounces").
 *
 * Google's relay sends its own format: `multipart/report` with an EMPTY `message/delivery-status` part, the failed
 * address in `X-Failed-Recipients`, the reason after "The response was:" in the text part, and the original headers in
 * a `text/rfc822-headers` part. Other servers send RFC 3464 status blocks (Final-Recipient, Action, Status,
 * Diagnostic-Code). Both are read; the status blocks win where both exist.
 */
final class BounceReport
{
    /** A reason is one line of at most this many characters */
    public const REASON_MAX = 500;

    /**
     * Whether a message is worth downloading, from its headers alone: a report, or mail from a mail system. Replies,
     * out-of-office answers and anything else are left alone.
     */
    public static function isCandidate(string $headerBlock): bool
    {
        $h = self::headers($headerBlock);
        if (preg_match('/^multipart\/report\b/i', $h['content-type'] ?? '')) {
            return true;
        }
        if (isset($h['x-failed-recipients'])) {
            return true;
        }

        return (bool) preg_match('/\b(mailer-daemon|postmaster|mail delivery (subsystem|system))\b/i', $h['from'] ?? '');
    }

    /**
     * The report's own identity, from its headers: its Message-ID (without <>) and Date (UTC, Y-m-d H:i:s), each null
     * when missing or unreadable. The same report read twice has the same Message-ID (BounceCheck stores it once).
     *
     * @return array{id: ?string, date: ?string}
     */
    public static function identity(string $headerBlock): array
    {
        $h = self::headers($headerBlock);
        $date = null;
        if (isset($h['date'])) {
            $time = strtotime(preg_replace('/\s*\([^)]*\)\s*$/', '', $h['date']));
            $date = $time !== false ? gmdate('Y-m-d H:i:s', $time) : null;
        }

        return ['id' => self::messageId($h['message-id'] ?? ''), 'date' => $date];
    }

    /**
     * @return ?array{kind: string, messageId: ?string, subject: ?string,
     *         recipients: list<array{address: string, action: string, status: ?string, reason: string}>}
     *         null when the message is not a delivery report. kind: `failure` (at least one recipient failed),
     *         `delay` (only delayed ones; Google sends a failure later if it gives up), `unreadable` (from a mail
     *         system, but no recipient could be read: listed, never dropped)
     */
    public static function parse(string $raw): ?array
    {
        [$headerBlock] = self::split($raw);
        if (!self::isCandidate($headerBlock)) {
            return null;
        }
        $headers = self::headers($headerBlock);
        $parts = self::leaves($raw);

        $original = null;
        $statusBlocks = [];
        $text = '';
        foreach ($parts as [$type, $partHeaders, $body]) {
            if ($type === 'message/delivery-status') {
                $statusBlocks = self::statusBlocks($body);
            } elseif ($type === 'text/rfc822-headers' || $type === 'message/rfc822') {
                $original ??= self::headers(self::split($body)[0]);
            } elseif ($type === 'text/plain' && $text === '') {
                $text = self::decode($body, $partHeaders);
            }
        }

        $messageId = self::messageId($original['message-id'] ?? '')
            ?? self::messageId($headers['in-reply-to'] ?? '')
            ?? self::messageId(self::lastId($headers['references'] ?? ''));
        $subject = isset($original['subject']) ? self::decodeWords($original['subject']) : null;
        $delay = (bool) preg_match('/\(delay\)|delayed|not delivered yet/i', $headers['subject'] ?? '');
        $textReason = self::textReason($text);

        $recipients = [];
        foreach ($statusBlocks as $block) {
            $address = self::address($block['final-recipient'] ?? $block['original-recipient'] ?? '');
            if ($address === null) {
                continue;
            }
            $action = strtolower(trim($block['action'] ?? 'failed'));
            $status = preg_match('/\b([245]\.\d{1,3}\.\d{1,3})\b/', $block['status'] ?? '', $m) ? $m[1] : null;
            $diagnostic = preg_replace('/^\s*[a-z-]+\s*;\s*/i', '', $block['diagnostic-code'] ?? '');
            $reason = $textReason !== null && stripos($text, $address) !== false ? $textReason
                : ($diagnostic !== '' ? $diagnostic : ($status !== null ? 'Status ' . $status : 'No reason given'));
            $recipients[] = ['address' => $address, 'action' => $action === 'delayed' ? 'delayed' : 'failed', 'status' => $status, 'reason' => self::oneLine($reason)];
        }
        // Google's format: the addresses in X-Failed-Recipients, one reason for the message
        if (!$recipients && !$delay) {
            foreach (preg_split('/\s*,\s*/', trim($headers['x-failed-recipients'] ?? '')) ?: [] as $entry) {
                if (($address = self::address($entry)) !== null) {
                    $recipients[] = ['address' => $address, 'action' => 'failed', 'status' => null, 'reason' => self::oneLine($textReason ?? 'No reason given')];
                }
            }
        }

        $failed = array_filter($recipients, fn ($r) => $r['action'] === 'failed');
        if ($failed) {
            $kind = 'failure';
        } elseif ($delay || $recipients) {
            return ['kind' => 'delay', 'messageId' => $messageId, 'subject' => $subject, 'recipients' => []];
        } else {
            $kind = 'unreadable';
        }

        return ['kind' => $kind, 'messageId' => $messageId, 'subject' => $subject, 'recipients' => array_values($recipients)];
    }

    /** [header block, body] */
    private static function split(string $raw): array
    {
        $parts = preg_split('/\n\n/', ltrim(str_replace("\r\n", "\n", $raw), "\n"), 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    /** @return array<string, string> lower-case name => unfolded value (the first of a repeated header) */
    private static function headers(string $block): array
    {
        $out = [];
        $block = preg_replace('/\r?\n[ \t]+/', ' ', str_replace("\r\n", "\n", $block));
        foreach (explode("\n", $block) as $line) {
            if (preg_match('/^([!-9;-~]+):\s*(.*)$/', $line, $m)) {
                $out[strtolower($m[1])] ??= trim($m[2]);
            }
        }

        return $out;
    }

    /**
     * The leaf parts of a message, depth first: [content type, headers, body]. A `message/rfc822` part is a leaf (the
     * original message: its headers are read, its parts are not).
     *
     * @return list<array{0: string, 1: array<string, string>, 2: string}>
     */
    private static function leaves(string $raw, int $depth = 0): array
    {
        [$headerBlock, $body] = self::split($raw);
        $headers = self::headers($headerBlock);
        $contentType = $headers['content-type'] ?? 'text/plain';
        $type = strtolower(trim(strtok($contentType, ';')));
        if (str_starts_with($type, 'multipart/') && $depth < 5
            && preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $contentType, $m)) {
            $boundary = $m[1] !== '' ? $m[1] : $m[2];
            $out = [];
            $chunks = explode("\n--" . $boundary, "\n" . $body);
            array_shift($chunks); // the preamble
            foreach ($chunks as $chunk) {
                if (str_starts_with($chunk, '--')) {
                    break; // the closing boundary
                }
                array_push($out, ...self::leaves(preg_replace('/^[ \t]*\n/', '', $chunk), $depth + 1));
            }

            return $out;
        }

        return [[$type, $headers, $body]];
    }

    /** A part's body as text: transfer encoding undone, converted to UTF-8 */
    private static function decode(string $body, array $headers): string
    {
        $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
        if ($encoding === 'base64') {
            $body = (string) base64_decode(preg_replace('/\s+/', '', $body));
        } elseif ($encoding === 'quoted-printable') {
            $body = quoted_printable_decode($body);
        }
        if (preg_match('/charset\s*=\s*"?([^";\s]+)/i', $headers['content-type'] ?? '', $m) && strcasecmp($m[1], 'utf-8') !== 0) {
            $converted = @mb_convert_encoding($body, 'UTF-8', $m[1]);
            $body = is_string($converted) ? $converted : $body;
        }

        return str_replace("\r\n", "\n", $body);
    }

    /** @return list<array<string, string>> the per-recipient blocks of a delivery-status part (the first block is the message's) */
    private static function statusBlocks(string $body): array
    {
        $blocks = preg_split('/\n\s*\n/', trim(str_replace("\r\n", "\n", $body))) ?: [];
        $out = [];
        foreach ($blocks as $block) {
            $fields = self::headers($block);
            if (isset($fields['final-recipient']) || isset($fields['original-recipient'])) {
                $out[] = $fields;
            }
        }

        return $out;
    }

    /** Google's text: the heading (** Address not found **) and the lines after "The response was:" */
    private static function textReason(string $text): ?string
    {
        if (!preg_match('/The response (?:was|from the remote server was):\s*\n+(.+?)(?:\n\s*\n|$)/is', $text, $m)) {
            return null;
        }
        $heading = preg_match('/\*\*\s*(.+?)\s*\*\*/', $text, $h) ? $h[1] . ': ' : '';

        return $heading . trim($m[1]);
    }

    /** The address in a header value (`rfc822; a@b`, `<a@b>`, `Name <a@b>`), or null */
    private static function address(string $value): ?string
    {
        $value = preg_replace('/^\s*rfc822\s*;/i', '', $value);
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $value, $m) || preg_match('/([^\s<>;,"]+@[^\s<>;,"]+)/', $value, $m)) {
            return AddressList::isAddress($m[1]) ? $m[1] : null;
        }

        return null;
    }

    /** A Message-ID without <> (as the email log stores it), or null */
    private static function messageId(string $value): ?string
    {
        return preg_match('/<([^<>\s]+)>/', $value, $m) ? $m[1] : null;
    }

    private static function lastId(string $references): string
    {
        preg_match_all('/<[^<>\s]+>/', $references, $m);

        return (string) end($m[0]);
    }

    /** RFC 2047 encoded words (=?UTF-8?B?...?=) in a header */
    private static function decodeWords(string $value): string
    {
        $decoded = @mb_decode_mimeheader($value);

        return trim(is_string($decoded) ? $decoded : $value);
    }

    private static function oneLine(string $text): string
    {
        return mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, self::REASON_MAX);
    }
}
