<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Mail\Mail;

/**
 * Per-tournament email sender: From address, sender name and Reply-To (#30).
 * Rules and the reasoning: tech_docs/design/tournament-sender.md.
 */
final class TournamentSender
{
    public const NAME_MAX = 100;

    /**
     * Domains a tournament From address may use: the component's "Sender domains" option, or the domain
     * of the site's own From address when the option is empty. Lower case, de-duplicated.
     *
     * @return string[]
     */
    public static function allowedDomains(string $option, string $siteFrom): array
    {
        $domains = array_filter(array_map(fn ($d) => strtolower(trim($d)), explode(',', $option)));
        if (!$domains && self::isAddress($siteFrom)) {
            $domains = [strtolower(substr($siteFrom, strrpos($siteFrom, '@') + 1))];
        }

        return array_values(array_unique($domains));
    }

    /** Why a From address cannot be saved, or null when it can (empty = use the site's). */
    public static function fromError(string $from, array $domains): ?string
    {
        $from = trim($from);
        if ($from === '') {
            return null;
        }
        if (!self::isAddress($from)) {
            return 'The From address "' . $from . '" is not a valid email address.';
        }
        if (!$domains) {
            return 'There is no sender domain to check the From address against: set the site\'s From email '
                . '(Global Configuration → Server → Mail) or Registration Forms → Options → Sender domains.';
        }
        $domain = strtolower(substr($from, strrpos($from, '@') + 1));
        if (!in_array($domain, $domains, true)) {
            return 'This site cannot send email as ' . $domain . ' addresses — put the address in Reply-To instead. '
                . 'Allowed sender domains: ' . implode(', ', $domains) . ' (Registration Forms → Options → Sender domains).';
        }

        return null;
    }

    public static function replyToError(string $replyTo): ?string
    {
        $replyTo = trim($replyTo);

        return $replyTo === '' || self::isAddress($replyTo) ? null
            : 'The Reply-To address "' . $replyTo . '" is not a valid email address.';
    }

    public static function nameError(string $name): ?string
    {
        return mb_strlen(trim($name)) > self::NAME_MAX ? 'The sender name can have at most ' . self::NAME_MAX . ' characters.' : null;
    }

    /**
     * The sender for a tournament's emails: its own values where set, otherwise the site's mail settings.
     *
     * @param array $tournament email_from, email_from_name, email_reply_to (missing = empty)
     * @param array $site       mailfrom, fromname, replyto, replytoname (Global Configuration)
     * @return array{from: string, fromName: string, replyTo: string, replyToName: string}
     */
    public static function resolve(array $tournament, array $site): array
    {
        $own = fn (string $key) => trim((string) ($tournament[$key] ?? ''));
        $replyTo = $own('email_reply_to');

        return [
            'from' => $own('email_from') ?: trim((string) ($site['mailfrom'] ?? '')),
            'fromName' => $own('email_from_name') ?: trim((string) ($site['fromname'] ?? '')),
            'replyTo' => $replyTo ?: trim((string) ($site['replyto'] ?? '')),
            'replyToName' => $replyTo !== '' ? '' : trim((string) ($site['replytoname'] ?? '')),
        ];
    }

    /** Set a resolved sender on a mailer (replaces whatever From / Reply-To it had). */
    public static function apply(Mail $mailer, array $sender): void
    {
        if ($sender['from'] !== '') {
            $mailer->setSender([$sender['from'], $sender['fromName'], false]);
        }
        $mailer->clearReplyTos();
        if ($sender['replyTo'] !== '') {
            $mailer->addReplyTo($sender['replyTo'], $sender['replyToName']);
        }
    }

    private static function isAddress(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n]/', $value);
    }
}
