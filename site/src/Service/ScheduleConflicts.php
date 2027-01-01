<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/**
 * Schedule conflicts of one self-schedule entry (plan Phase 7, U10; tech_docs/ADMIN.md "Schedule conflicts"): a picked time
 * that overlaps one of the team's block events, or another question's pick, for a student who is in both. Passing
 * time is not a conflict (it stays a warning). A conflict is allowed when its question allows conflicts; between two
 * questions, when either does. Joomla-free apart from its messages (Text): the server check, the import, the admin pages and the tests read it.
 */
final class ScheduleConflicts
{
    /** Day prefixes of a timeslot ("Sat 09:00"); a slot without one is on day 0. */
    private const DAYS = ['mon' => 0, 'tue' => 1, 'tues' => 1, 'wed' => 2, 'thu' => 3, 'thurs' => 3, 'fri' => 4, 'sat' => 5, 'sun' => 6];

    /** "Sat 09:00" / "09:00" => minutes from Monday 00:00 (the widget's parseTime()). */
    public static function minutes(string $time): int
    {
        $parts = preg_split('/\s+/', trim($time), 2);
        $day = 0;
        if (count($parts) === 2) {
            $day = self::DAYS[strtolower(rtrim($parts[0], '.'))] ?? 0;
            $parts = [$parts[1]];
        }
        $hm = explode(':', $parts[0]);

        return $day * 1440 + (int) ($hm[0] ?? 0) * 60 + (int) ($hm[1] ?? 0);
    }

    /**
     * The picked times of a stored SCHEDULE answer: "Sat 09:00:selected | …" => ["Sat 09:00", …]. Availability
     * answers: every state but not_available (a time marked "not available" is not a time the team takes).
     *
     * @return string[]
     */
    public static function picks(string $answer): array
    {
        $out = [];
        foreach (array_map('trim', explode('|', $answer)) as $part) {
            $colon = strrpos($part, ':');
            if ($colon === false) {
                continue;
            }
            $state = trim(substr($part, $colon + 1));
            if ($state === 'not_available' || ctype_digit($state)) {
                continue;
            }
            $slot = trim(substr($part, 0, $colon));
            if ($slot !== '') {
                $out[] = $slot;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Every conflict of one entry.
     *
     * @param array $fields   fieldId => ['label' => string, 'fullName' => string, 'length' => int (minutes),
     *                        'allow' => bool], the form's SCHEDULE questions in form order
     * @param array $picks    fieldId => [startTime, …] picked times (picks())
     * @param array $students [['name' => string, 'events' => [fullName, …]], …] the team's students
     * @param array $blocks   [['fullName' => string, 'abbreviation' => string, 'startTime' => string, 'length' => int], …]
     *                        the block-event times of this team
     * @param bool  $pairs    also between two questions' picks (single_select; availability answers are not
     *                        placements, so only block events count there)
     * @return array[] ['field' => id, 'slot' => time, 'with' => ['kind' => 'block', 'name', 'abbreviation', 'startTime']
     *                 | ['kind' => 'pick', 'field' => id, 'slot' => time], 'students' => [names], 'allowed' => bool]
     */
    public static function find(array $fields, array $picks, array $students, array $blocks, bool $pairs = true): array
    {
        $takers = fn (array $names) => array_values(self::takers($students, $names));
        $span = fn (string $start, int $length) => [self::minutes($start), self::minutes($start) + $length];
        $overlap = fn (array $a, array $b) => $a[0] < $b[1] && $b[0] < $a[1];

        $out = [];
        $ids = array_keys($fields);
        foreach ($ids as $x => $id) {
            $f = $fields[$id];
            $name = trim((string) $f['fullName']);
            foreach ($picks[$id] ?? [] as $slot) {
                $at = $span($slot, (int) $f['length']);
                foreach ($blocks as $b) {
                    $who = $takers([$name, trim((string) $b['fullName'])]);
                    if ($who && $overlap($at, $span((string) $b['startTime'], (int) $b['length']))) {
                        $out[] = ['field' => $id, 'slot' => $slot, 'students' => $who, 'allowed' => !empty($f['allow']),
                            'with' => ['kind' => 'block', 'name' => trim((string) $b['fullName']),
                                'abbreviation' => (string) ($b['abbreviation'] ?? ''), 'startTime' => (string) $b['startTime']]];
                    }
                }
                if (!$pairs) {
                    continue;
                }
                foreach (array_slice($ids, $x + 1) as $other) {
                    $g = $fields[$other];
                    $who = $takers([$name, trim((string) $g['fullName'])]);
                    if (!$who) {
                        continue;
                    }
                    foreach ($picks[$other] ?? [] as $otherSlot) {
                        if ($overlap($at, $span($otherSlot, (int) $g['length']))) {
                            $out[] = ['field' => $id, 'slot' => $slot, 'students' => $who,
                                'allowed' => !empty($f['allow']) || !empty($g['allow']),
                                'with' => ['kind' => 'pick', 'field' => $other, 'slot' => $otherSlot]];
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Every pair of one student's times that overlap, or are closer than the larger of their two passing times (the
     * solver's rule, ScheduleSolver::clashCheck()): a pick and a block event, two picks, two block events. The
     * Schedule report reads it (plan Phase 7, U7); find() is the server's check (overlaps that involve a pick).
     *
     * @param array $fields   as find(), each also 'passingTime' (minutes)
     * @param array $picks    as find()
     * @param array $students as find(); the keys come back in 'studentKeys'
     * @param array $blocks   as find(), each also 'passingTime'
     * @param bool  $pairs    picks are placements (single_select). Availability marks are not: they are checked for
     *                        overlaps with block events only, as in find()
     * @return array[] ['a' => place, 'b' => place, 'gap' => minutes between them (negative: they overlap), 'needed' =>
     *                 the passing time, 'students' => [names], 'studentKeys' => [keys of $students], 'allowed' => an
     *                 overlap one of the questions allows (never between two block events)]; a place is
     *                 ['kind' => 'pick', 'field' => id, 'slot' => time] or ['kind' => 'block', 'index' => key in
     *                 $blocks, 'name', 'abbreviation', 'startTime']
     */
    public static function clashes(array $fields, array $picks, array $students, array $blocks, bool $pairs = true): array
    {
        $places = [];
        foreach ($fields as $id => $f) {
            foreach ($picks[$id] ?? [] as $slot) {
                $start = self::minutes($slot);
                $places[] = ['place' => ['kind' => 'pick', 'field' => $id, 'slot' => $slot], 'event' => trim((string) $f['fullName']),
                    'span' => [$start, $start + (int) $f['length']], 'passing' => max(0, (int) ($f['passingTime'] ?? 0)), 'allow' => !empty($f['allow'])];
            }
        }
        foreach ($blocks as $i => $b) {
            $start = self::minutes((string) $b['startTime']);
            $places[] = ['place' => ['kind' => 'block', 'index' => $i, 'name' => trim((string) $b['fullName']),
                'abbreviation' => (string) ($b['abbreviation'] ?? ''), 'startTime' => (string) $b['startTime']],
                'event' => trim((string) $b['fullName']), 'span' => [$start, $start + (int) $b['length']],
                'passing' => max(0, (int) ($b['passingTime'] ?? 0)), 'allow' => false];
        }

        $out = [];
        foreach ($places as $x => $p) {
            foreach (array_slice($places, $x + 1) as $q) {
                $marks = !$pairs && ($p['place']['kind'] === 'pick' || $q['place']['kind'] === 'pick');
                if ($marks && $p['place']['kind'] === $q['place']['kind']) {
                    continue;   // two availability marks
                }
                $who = self::takers($students, [$p['event'], $q['event']]);
                if (!$who) {
                    continue;
                }
                $gap = max($q['span'][0] - $p['span'][1], $p['span'][0] - $q['span'][1]);
                $needed = max($p['passing'], $q['passing']);
                if ($gap >= $needed || ($gap >= 0 && $marks)) {
                    continue;
                }
                $out[] = ['a' => $p['place'], 'b' => $q['place'], 'gap' => $gap, 'needed' => $needed,
                    'students' => array_values($who), 'studentKeys' => array_keys($who), 'allowed' => $gap < 0 && ($p['allow'] || $q['allow'])];
            }
        }

        return $out;
    }

    /** "Oral Argument" at Mon 09:00, or the block event Written Advocacy (WA) at Mon 09:00: a place of clashes(). */
    public static function describePlace(array $place, array $fields): string
    {
        if ($place['kind'] === 'block') {
            return self::blockAt($place['name'], $place['abbreviation'], $place['startTime']);
        }

        return Text::sprintf('COM_REGFORMS_CLASH_QUESTION_AT', $fields[$place['field']]['label'] ?? ('#' . $place['field']), $place['slot']);
    }

    /** One line per clash of clashes(): an overlap ("… overlaps … for Ann") or passing time ("… are 5 min apart …"). */
    public static function describeClash(array $clash, array $fields): string
    {
        $a = self::describePlace($clash['a'], $fields);
        $b = self::describePlace($clash['b'], $fields);
        $who = implode(', ', $clash['students']);
        if ($clash['gap'] < 0) {
            return Text::sprintf($clash['allowed'] ? 'COM_REGFORMS_CLASH_OVERLAPS_ALLOWED' : 'COM_REGFORMS_CLASH_OVERLAPS', ucfirst($a), $b, $who);
        }

        return Text::sprintf('COM_REGFORMS_CLASH_PASSING', ucfirst($a), $b, $clash['gap'], $who, $clash['needed']);
    }

    /** "the block event Robot Hockey (RH) at Sat 09:00" (without the brackets when there is no abbreviation). */
    private static function blockAt(string $name, string $abbreviation, string $at): string
    {
        return $abbreviation !== '' ? Text::sprintf('COM_REGFORMS_CLASH_BLOCK_ABBR_AT', $name, $abbreviation, $at) : Text::sprintf('COM_REGFORMS_CLASH_BLOCK_AT', $name, $at);
    }

    /** The students in every one of $events, by key: key => name. */
    private static function takers(array $students, array $events): array
    {
        $out = [];
        foreach ($students as $key => $st) {
            $mine = array_map(fn ($e) => trim((string) $e), $st['events'] ?? []);
            if (!array_diff($events, $mine)) {
                $out[$key] = (string) $st['name'];
            }
        }

        return $out;
    }

    /** The picks a conflict involves, as "fieldId|time" keys (what the public form posts as confirmed). @return string[] */
    public static function keys(array $conflict): array
    {
        $keys = [$conflict['field'] . '|' . $conflict['slot']];
        if ($conflict['with']['kind'] === 'pick') {
            $keys[] = $conflict['with']['field'] . '|' . $conflict['with']['slot'];
        }

        return $keys;
    }

    /** "the block event Robot Hockey (RH) at Sat 09:00" / "“Bridge” at Sat 09:30", for messages and chips. */
    public static function describeWith(array $conflict, array $fields): string
    {
        $w = $conflict['with'];
        if ($w['kind'] === 'block') {
            return self::blockAt($w['name'], $w['abbreviation'], $w['startTime']);
        }

        return Text::sprintf('COM_REGFORMS_CLASH_QUESTION_AT', $fields[$w['field']]['label'] ?? ('#' . $w['field']), $w['slot']);
    }

    /** One line per conflict: "“Bridge” at Sat 09:00 overlaps … for Ann, Ben". */
    public static function describe(array $conflict, array $fields): string
    {
        return Text::sprintf('COM_REGFORMS_CLASH_OVERLAPS', Text::sprintf('COM_REGFORMS_CLASH_QUESTION_AT', $fields[$conflict['field']]['label'] ?? ('#' . $conflict['field']), $conflict['slot']),
            self::describeWith($conflict, $fields), implode(', ', $conflict['students']));
    }
}
