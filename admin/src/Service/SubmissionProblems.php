<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

/**
 * What needs a look on the Submissions page (N36): per division row, its problems from the data its chips carry - team
 * status, schedule conflicts, block-event clashes, pair-rule breaks (Phase 13a), email failures and bounces. They feed the Problems panel, the
 * Problem filter and the stats card. Joomla-free. Rules: tech_docs/ADMIN.md "Problems".
 */
final class SubmissionProblems
{
    /** kind => [chip label, chip class]; an email problem takes its chip's own label and tone */
    public const KINDS = [
        'conflict'          => ['Schedule conflict', 'rf-error'],
        'conflict-accepted' => ['Conflict accepted', 'rf-pending'],
        'block-clash'       => ['Block clash', 'rf-error'],
        'pair-rule'         => ['Pair rule', 'rf-pending'],
        'email'             => ['Email failed or bounced', 'rf-error'],
        'duplicate'         => ['Duplicate', 'rf-error'],
        'not-on-list'       => ['Not on the list', 'rf-pending'],
    ];

    /**
     * The problems of one division row.
     *
     * @param array|null  $sub      the entry (getDivisionSubmissions()['submissions'] item); null for a team without one
     * @param string|null $status   the row's team status (null without a team field)
     * @param string      $team     the row's answer to the team field
     * @param int         $sameTeam how many entries chose this team (for Duplicate)
     * @return array<int, array{kind: string, label: string, class: string, text: string}>
     */
    public static function of(?array $sub, ?string $status, string $team = '', int $sameTeam = 0): array
    {
        $out = [];
        $add = function (string $kind, string $text, ?string $label = null, ?string $class = null) use (&$out): void {
            $out[] = ['kind' => $kind, 'label' => $label ?? self::KINDS[$kind][0], 'class' => $class ?? self::KINDS[$kind][1], 'text' => $text];
        };

        if ($status === 'duplicate') {
            $add('duplicate', $sameTeam . ' entries chose ' . $team . '; each team needs one.');
        } elseif ($status === 'not_on_list') {
            $add('not-on-list', '"' . $team . '" is not one of the team question\'s choices.');
        }
        if ($sub === null) {
            return $out;
        }
        if ($sub['scheduleConflict'] ?? null) {
            $c = $sub['scheduleConflict'];
            $add($c['accepted'] ? 'conflict-accepted' : 'conflict', implode('; ', $c['lines']));
        }
        if ($sub['blockClash'] ?? null) {
            $add('block-clash', implode(' ', $sub['blockClash']));
        }
        if ($sub['pairRule'] ?? null) {
            $add('pair-rule', implode('; ', $sub['pairRule']) . '. Move one of the two teams so both times follow the rule.');
        }
        if ($sub['emailFlag'] ?? null) {
            $f = $sub['emailFlag'];
            $add('email', str_replace("\n", '; ', $f['title']), $f['label'], 'rf-' . $f['tone']);
        }

        return $out;
    }

    /** One clash as a sentence; $who: the entry it is on, when not the row's own (e.g. the student) */
    public static function clashLine(array $c, string $who = ''): string
    {
        return ($who !== '' ? $who . ': ' : '') . '"' . $c['first'] . '" (' . \Joomla\Component\Regforms\Site\Service\BlockClash::timeLabel($c['firstStart'])
            . ') and "' . $c['second'] . '" (' . \Joomla\Component\Regforms\Site\Service\BlockClash::timeLabel($c['secondStart'])
            . ') overlap for team ' . $c['team'] . '.';
    }
}
