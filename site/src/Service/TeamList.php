<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/**
 * The team-id lists of block-event timeslots (`schedule_config.blockEvents[].timeslots[].teams`), e.g.
 * "1-15, 22, 63-87" (tech_docs/DATABASE.md, "Schedule configuration"). One parser for the schedule
 * validator, the form-definition save check and import, and the admin counts; media/js/team-list.js is its
 * twin for the editor, held to the same cases (tests/Unit/team-list-cases.json).
 *
 * Items are separated by commas. "a-b" with both ends whole numbers is an inclusive range; anything else
 * is one literal team id ("12-B"). Team ids compare by key(): "012" and "12" are the same team.
 */
final class TeamList
{
    /** Largest range allowed in one item */
    public const MAX_RANGE = 1000;

    private const RANGE = '/^(\d+)\s*-\s*(\d+)$/';

    /**
     * The teams of a list, in order and without repeats, and what is wrong with it. An item that is
     * wrong is kept as a literal id (what it meant before ranges existed), so stored lists keep working.
     *
     * @return array{teams: string[], errors: string[]}
     */
    public static function parse(string $list): array
    {
        $teams = [];
        $errors = [];
        $add = function (string $team) use (&$teams): void {
            $teams[self::key($team)] ??= $team;
        };
        foreach (explode(',', $list) as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (preg_match(self::RANGE, $item, $m)) {
                [$from, $to] = [(int) $m[1], (int) $m[2]];
                if ($to < $from) {
                    $errors[] = Text::sprintf('COM_REGFORMS_TEAMLIST_BACKWARDS', $item, $m[2], $m[1]);
                } elseif ($to - $from + 1 > self::MAX_RANGE) {
                    $errors[] = Text::sprintf('COM_REGFORMS_TEAMLIST_TOO_WIDE', $item, self::MAX_RANGE);
                } else {
                    // "08-11" keeps its padding (08, 09, 10, 11)
                    $width = ($m[1][0] === '0' && strlen($m[1]) === strlen($m[2])) ? strlen($m[1]) : 0;
                    for ($n = $from; $n <= $to; $n++) {
                        $add($width ? str_pad((string) $n, $width, '0', STR_PAD_LEFT) : (string) $n);
                    }
                    continue;
                }
            } elseif (preg_match('/\s/', $item)) {
                $errors[] = Text::sprintf('COM_REGFORMS_TEAMLIST_SPACE', $item);
            }
            $add($item);
        }

        return ['teams' => array_values($teams), 'errors' => $errors];
    }

    /** @return string[] */
    public static function expand(string $list): array
    {
        return self::parse($list)['teams'];
    }

    /** The comparison key of a team id: trimmed, leading zeros dropped from whole numbers. */
    public static function key(string $team): string
    {
        $team = trim($team);

        return ctype_digit($team) ? (ltrim($team, '0') ?: '0') : $team;
    }

    /** Whether $team is on the list (an empty team id is on no list). */
    public static function contains(string $list, string $team): bool
    {
        if (trim($team) === '') {
            return false;
        }

        return in_array(self::key($team), array_map([self::class, 'key'], self::expand($list)), true);
    }

    /**
     * Teams listed in more than one timeslot of one block event: key => the slots ("9:00", "Sat 10:30").
     *
     * @return array<string, string[]>
     */
    public static function duplicatesAcrossSlots(array $timeslots): array
    {
        $slotsOf = [];
        foreach ($timeslots as $ts) {
            if (!is_array($ts)) {
                continue;
            }
            $label = self::slotLabel($ts);
            foreach (self::expand((string) ($ts['teams'] ?? '')) as $team) {
                $slotsOf[self::key($team)][] = $label;
            }
        }

        return array_filter($slotsOf, fn ($slots) => count($slots) > 1);
    }

    /**
     * What is wrong with the team lists of a schedule configuration's block events, as messages naming the
     * event, team and slots. Each block event is checked on its own (two may share a full name).
     *
     * @return string[]
     */
    public static function blockEventErrors(array $blockEvents): array
    {
        $errors = [];
        foreach (array_values($blockEvents) as $i => $be) {
            if (!is_array($be) || !is_array($be['timeslots'] ?? null)) {
                continue;
            }
            $name = trim((string) ($be['fullName'] ?? '')) ?: trim((string) ($be['abbreviation'] ?? '')) ?: Text::sprintf('COM_REGFORMS_TEAMLIST_BLOCK_N', $i + 1);
            foreach ($be['timeslots'] as $ts) {
                foreach (is_array($ts) ? self::parse((string) ($ts['teams'] ?? ''))['errors'] : [] as $error) {
                    $errors[] = Text::sprintf('COM_REGFORMS_TEAMLIST_SLOT_ERROR', $name, self::slotLabel($ts), $error);
                }
            }
            foreach (self::duplicatesAcrossSlots($be['timeslots']) as $team => $slots) {
                $last = array_pop($slots);
                $errors[] = Text::sprintf('COM_REGFORMS_TEAMLIST_TWICE', $team, $name, implode(', ', $slots), $last);
            }
        }

        return $errors;
    }

    /** "9:00", or "Sat 9:00" when the slot has a day */
    private static function slotLabel(array $ts): string
    {
        $time = preg_replace('/^0(\d:)/', '$1', trim((string) ($ts['startTime'] ?? '')));

        return trim(trim((string) ($ts['day'] ?? '')) . ' ' . $time);
    }
}
