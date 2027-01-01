<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/**
 * The pair rule (plan Phase 13a, N46): how the times of a main team and its alternate team in a paired event may
 * relate. Joomla-free apart from its wording (Text); one function for the solver's hard rule, the rule check of a proposal and of pins, the
 * Schedule report and the public page's server check (tech_docs/MAINTENANCE.md, "Adding a Schedule Solver rule").
 *
 * Two times either overlap (share at least a quarter of the event) or not, and the alternate starts at or after the
 * main team (equal starts count as after) or before it. That makes four combinations; three can be allowed, one
 * each (the fourth, no overlap with the alternate before the main team, is never allowed):
 *
 *   overlapAfter   overlap, alternate after main  (a)
 *   apartAfter     no overlap, alternate after main  (b)
 *   overlapBefore  overlap, alternate before main  (c)
 *
 * Times are minutes on one clock (a slot's startMin/endMin, days included), so "after" holds across days.
 */
final class PairRule
{
    public const KEYS = ['overlapAfter', 'apartAfter', 'overlapBefore'];

    /** Today's rule before the settings existed: overlap, either order (a + c). */
    public const DEFAULT_ALLOW = ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true];

    /** The allowed combinations of a stored setting: three booleans; a missing setting is the default (a + c). */
    public static function allow(mixed $raw): array
    {
        if (!is_array($raw)) {
            return self::DEFAULT_ALLOW;
        }

        return array_combine(self::KEYS, array_map(fn ($k) => !empty($raw[$k]), self::KEYS));
    }

    /** The two times share at least a quarter of the event (an event of no length is never shared). */
    public static function overlaps(int $aStart, int $aEnd, int $bStart, int $bEnd, int $length): bool
    {
        return $length > 0 && 4 * (min($aEnd, $bEnd) - max($aStart, $bStart)) >= $length;
    }

    /** Which combination the two times make: one of KEYS, or 'apartBefore' (never allowed). */
    public static function scenario(int $mainStart, int $mainEnd, int $altStart, int $altEnd, int $length): string
    {
        $overlap = self::overlaps($mainStart, $mainEnd, $altStart, $altEnd, $length);
        if ($altStart >= $mainStart) {
            return $overlap ? 'overlapAfter' : 'apartAfter';
        }

        return $overlap ? 'overlapBefore' : 'apartBefore';
    }

    /** A combination in words, for messages. */
    public static function describe(string $scenario): string
    {
        $key = [
            'overlapAfter' => 'COM_REGFORMS_PAIR_SCENARIO_OVERLAP_AFTER',
            'apartAfter' => 'COM_REGFORMS_PAIR_SCENARIO_APART_AFTER',
            'overlapBefore' => 'COM_REGFORMS_PAIR_SCENARIO_OVERLAP_BEFORE',
            'apartBefore' => 'COM_REGFORMS_PAIR_SCENARIO_APART_BEFORE',
        ][$scenario] ?? null;

        return $key !== null ? Text::_($key) : $scenario;
    }

    /** Whether the two times follow the rule when $allow is ticked. */
    public static function allowed(int $mainStart, int $mainEnd, int $altStart, int $altEnd, int $length, array $allow): bool
    {
        return !empty($allow[self::scenario($mainStart, $mainEnd, $altStart, $altEnd, $length)]);
    }

    /** Nothing ticked: no combination is allowed. */
    public static function noneAllowed(array $allow): bool
    {
        return !array_filter(array_map(fn ($k) => !empty($allow[$k]), self::KEYS));
    }
}
