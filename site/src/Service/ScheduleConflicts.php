<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * Schedule conflicts of one self-schedule entry (plan Phase 7, U10; tech_docs/ADMIN.md "Schedule conflicts"): a picked time
 * that overlaps one of the team's block events, or another question's pick, for a student who is in both. Passing
 * time is not a conflict (it stays a warning). A conflict is allowed when its question allows conflicts; between two
 * questions, when either does. Joomla-free: the server check, the import, the admin pages and the tests read it.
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
        $takers = function (array $names) use ($students): array {
            $out = [];
            foreach ($students as $st) {
                $events = array_map(fn ($e) => trim((string) $e), $st['events'] ?? []);
                if (!array_diff($names, $events)) {
                    $out[] = (string) $st['name'];
                }
            }

            return $out;
        };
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

    /** The picks a conflict involves, as "fieldId|time" keys (what the public form posts as confirmed). @return string[] */
    public static function keys(array $conflict): array
    {
        $keys = [$conflict['field'] . '|' . $conflict['slot']];
        if ($conflict['with']['kind'] === 'pick') {
            $keys[] = $conflict['with']['field'] . '|' . $conflict['with']['slot'];
        }

        return $keys;
    }

    /** "the block event Robot Hockey (RH) at Sat 09:00" / "\"Bridge\" at Sat 09:30", for messages and chips. */
    public static function describeWith(array $conflict, array $fields): string
    {
        $w = $conflict['with'];
        if ($w['kind'] === 'block') {
            return 'the block event ' . $w['name'] . ($w['abbreviation'] !== '' ? ' (' . $w['abbreviation'] . ')' : '') . ' at ' . $w['startTime'];
        }

        return '"' . ($fields[$w['field']]['label'] ?? ('#' . $w['field'])) . '" at ' . $w['slot'];
    }

    /** One line per conflict: "\"Bridge\" at Sat 09:00 overlaps … for Ann, Ben". */
    public static function describe(array $conflict, array $fields): string
    {
        return '"' . ($fields[$conflict['field']]['label'] ?? ('#' . $conflict['field'])) . '" at ' . $conflict['slot']
            . ' overlaps ' . self::describeWith($conflict, $fields) . ' for ' . implode(', ', $conflict['students']);
    }
}
