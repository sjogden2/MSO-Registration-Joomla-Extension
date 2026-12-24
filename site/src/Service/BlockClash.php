<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * Block-event clashes on the events question (N8): two events a student ticks whose block-event times for the team
 * overlap. Refused on the public form, on the server (also for managers and the CSV import) and live on the page.
 * Overlap only: passing time is not checked (block schedules are placed to avoid it). Joomla-free; the twin
 * media/js/block-clash.js is held to the same cases (tests/Unit/block-clash-cases.json). Rules: tech_docs/FRONTEND.md.
 */
final class BlockClash
{
    /**
     * The block-event times of a team: the slots of the schedule configuration's block events whose team list has it.
     *
     * @param array $blockEvents schedule_config.blockEvents
     * @return array<int, array{name: string, start: string, length: int}> start: "Sat 09:00" or "09:00"
     */
    public static function blocksFor(array $blockEvents, string $team): array
    {
        $out = [];
        foreach ($blockEvents as $be) {
            foreach ($be['timeslots'] ?? [] as $ts) {
                if (TeamList::contains((string) ($ts['teams'] ?? ''), $team)) {
                    $day = trim((string) ($ts['day'] ?? ''));
                    $time = trim((string) ($ts['startTime'] ?? ''));
                    $out[] = ['name' => (string) ($be['fullName'] ?? ''), 'start' => $day !== '' ? $day . ' ' . $time : $time,
                        'length' => (int) ($be['length'] ?? 0)];
                }
            }
        }

        return $out;
    }

    /**
     * The pairs of ticked events whose block times overlap, earliest first.
     *
     * @param string[] $events the ticked choices
     * @return array<int, array{first: string, firstStart: string, second: string, secondStart: string}>
     */
    public static function find(array $blocks, array $events): array
    {
        $mine = array_values(array_filter($blocks, fn ($b) => in_array($b['name'], $events, true)));
        usort($mine, fn ($a, $b) => [ScheduleConflicts::minutes($a['start']), $a['name']] <=> [ScheduleConflicts::minutes($b['start']), $b['name']]);
        $out = [];
        for ($x = 0; $x < count($mine); $x++) {
            for ($y = $x + 1; $y < count($mine); $y++) {
                [$a, $b] = [$mine[$x], $mine[$y]];
                $aStart = ScheduleConflicts::minutes($a['start']);
                $bStart = ScheduleConflicts::minutes($b['start']);
                if ($aStart < $bStart + $b['length'] && $bStart < $aStart + $a['length']) {
                    $out[] = ['first' => $a['name'], 'firstStart' => $a['start'], 'second' => $b['name'], 'secondStart' => $b['start']];
                }
            }
        }

        return $out;
    }

    /** The refusal: one sentence per clash, then whom to contact. $team: "team 15" or "your team". */
    public static function message(array $clashes, string $team): string
    {
        $parts = array_map(fn ($c) => '"' . $c['first'] . '" (' . self::timeLabel($c['firstStart']) . ') and "' . $c['second'] . '" ('
            . self::timeLabel($c['secondStart']) . ') overlap for ' . $team . ', so a student cannot take both.', $clashes);
        $parts[] = 'Contact your tournament director to discuss your options.';

        return implode(' ', $parts);
    }

    /** "Sat 09:00" => "Sat 9:00 AM"; "13:05" => "1:05 PM". */
    public static function timeLabel(string $start): string
    {
        $parts = preg_split('/\s+/', trim($start));
        $hm = explode(':', (string) array_pop($parts));
        $h = (int) ($hm[0] ?? 0);
        $time = (($h % 12) ?: 12) . ':' . str_pad((string) (int) ($hm[1] ?? 0), 2, '0', STR_PAD_LEFT) . ($h < 12 ? ' AM' : ' PM');

        return $parts ? implode(' ', $parts) . ' ' . $time : $time;
    }
}
