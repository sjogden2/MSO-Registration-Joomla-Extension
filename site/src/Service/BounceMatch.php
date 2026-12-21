<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * What to store for one delivery report (plan Phase 12): the decision part of BounceCheck, Joomla-free. A report is
 * ours only when its Message-ID names a logged send; reports about other mail (the bounce user also gets the
 * tournament groups' own mail) and sends of hidden tournaments are left alone. tech_docs/EMAIL_SYSTEM.md "Bounces".
 */
final class BounceMatch
{
    public const STORE = 'store';
    public const DELAY = 'delay';
    public const NOT_OURS = 'not_ours';
    public const HIDDEN = 'hidden';

    /**
     * @param array $report BounceReport::parse()
     * @param ?array{log_id: int, hidden: bool, recipients: list<array{id: int, address: string}>} $send the logged
     *        send the report's Message-ID names, null when none does
     * @return array{outcome: string, rows: list<array{log_id: int, recipient_id: ?int, address: string, kind: string,
     *         status: ?string, reason: string}>} outcome: store (rows to store), delay, not_ours or hidden (no rows)
     */
    public static function rows(array $report, ?array $send): array
    {
        if ($report['kind'] === 'delay') {
            return ['outcome' => self::DELAY, 'rows' => []];
        }
        if ($send === null || ($report['messageId'] ?? null) === null) {
            return ['outcome' => self::NOT_OURS, 'rows' => []];
        }
        if ($send['hidden']) {
            return ['outcome' => self::HIDDEN, 'rows' => []];
        }
        $byAddress = [];
        foreach ($send['recipients'] as $r) {
            $byAddress[strtolower($r['address'])] ??= (int) $r['id'];
        }

        if ($report['kind'] === 'unreadable') {
            return ['outcome' => self::STORE, 'rows' => [[
                'log_id' => (int) $send['log_id'], 'recipient_id' => null, 'address' => '', 'kind' => 'unreadable', 'status' => null,
                'reason' => 'A delivery report the component could not read: open it in the bounce mailbox.',
            ]]];
        }

        $rows = [];
        foreach ($report['recipients'] as $r) {
            $key = strtolower($r['address']);
            if ($r['action'] !== 'failed' || isset($rows[$key])) {
                continue;
            }
            $rows[$key] = [
                'log_id' => (int) $send['log_id'], 'recipient_id' => $byAddress[$key] ?? null, 'address' => $r['address'],
                'kind' => 'failure', 'status' => $r['status'], 'reason' => $r['reason'],
            ];
        }

        return ['outcome' => self::STORE, 'rows' => array_values($rows)];
    }
}
