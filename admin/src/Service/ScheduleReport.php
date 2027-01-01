<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\ScheduleConflicts;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Component\Regforms\Site\Service\TeamList;

/**
 * The Schedule report of one self-schedule form (plan Phase 7, U7; tech_docs/ADMIN.md "Schedule report"): every team
 * against every event (the form's schedule questions, then the block events) as stored today, with the flags, and
 * the same as CSV rows per team or per student. Read-only. Joomla-free: SchedulereportModel loads the data.
 */
final class ScheduleReport
{
    public const MISSING = 'missing';
    public const CONFLICT = 'conflict';
    public const CONFLICT_ACCEPTED = 'conflict_accepted';
    public const PASSING = 'passing';
    public const PAIR_RULE = 'pair_rule';
    public const NOT_SUBMITTED = 'not_submitted';

    /** Flag types in the order they are shown and counted. */
    public const FLAGS = [self::MISSING, self::CONFLICT, self::CONFLICT_ACCEPTED, self::PAIR_RULE, self::PASSING];

    /** availability state => the language key of its name */
    private const STATES = ['preferred' => 'COM_REGFORMS_AVAIL_PREFERRED', 'available' => 'COM_REGFORMS_AVAIL_AVAILABLE', 'if_needed' => 'COM_REGFORMS_AVAIL_IF_NEEDED'];

    /**
     * @param array  $fields      fieldId => ['label', 'fullName', 'abbreviation', 'length', 'passingTime', 'allow',
     *                            'required'], the form's schedule questions in form order
     * @param array  $blockEvents the schedule configuration's block events (fullName, abbreviation, length,
     *                            passingTime, timeslots: day, startTime, teams)
     * @param string $variant     single_select or availability
     * @param array  $teams       in display order: ['number' => team number, 'label' => the team field's answer or
     *                            null, 'entryId' => the self-schedule entry or null, 'students' => [['name',
     *                            'events' => [fullName, …]], …], 'answers' => fieldId => stored answer, 'notShown' =>
     *                            fieldId => why its show rule hides it]
     * @param array  $pairBreaks  team key (TeamList::key) => [['fieldId', 'text', 'count'], …]: stored picks that break the
     *                            pair rule (PairCheck::breaksOfForm(), on both teams; 'count' on one of them for the totals)
     * @return array ['columns' => key => column, 'teams' => rows, 'students' => rows, 'totals' => counts]
     */
    public static function build(array $fields, array $blockEvents, string $variant, array $teams, array $pairBreaks = []): array
    {
        $single = $variant !== 'availability';
        $columns = [];
        foreach ($fields as $id => $f) {
            $columns['f' . $id] = ['kind' => 'field', 'field' => (int) $id, 'title' => (string) $f['label'], 'fullName' => trim((string) $f['fullName']),
                'short' => trim((string) ($f['abbreviation'] ?? '')) ?: (string) $f['label'], 'required' => !empty($f['required'])];
        }
        $blockEvents = array_values(array_filter($blockEvents, 'is_array'));
        foreach ($blockEvents as $i => $be) {
            $name = trim((string) ($be['fullName'] ?? ''));
            $columns['b' . $i] = ['kind' => 'block', 'index' => $i, 'title' => $name, 'fullName' => $name,
                'short' => trim((string) ($be['abbreviation'] ?? '')) ?: $name, 'required' => false];
        }

        $totals = ['teams' => count($teams), 'submitted' => 0, self::NOT_SUBMITTED => 0] + array_fill_keys(self::FLAGS, 0);
        $rows = [];
        $studentRows = [];
        foreach ($teams as $team) {
            $students = array_values($team['students'] ?? []);
            $has = fn (string $event) => array_values(array_filter($students, fn ($st) => in_array($event, array_map('trim', $st['events'] ?? []), true)));
            $submitted = !empty($team['entryId']);
            $totals[$submitted ? 'submitted' : self::NOT_SUBMITTED]++;

            // The team's block-event times (the timeslots its number is listed in), each with its column
            $blocks = [];
            foreach ($blockEvents as $i => $be) {
                foreach (is_array($be['timeslots'] ?? null) ? $be['timeslots'] : [] as $ts) {
                    if (is_array($ts) && TeamList::contains((string) ($ts['teams'] ?? ''), (string) $team['number'])) {
                        $day = trim((string) ($ts['day'] ?? ''));
                        $blocks[] = ['fullName' => trim((string) ($be['fullName'] ?? '')), 'abbreviation' => (string) ($be['abbreviation'] ?? ''),
                            'startTime' => ($day !== '' ? $day . ' ' : '') . trim((string) ($ts['startTime'] ?? '')),
                            'length' => (int) ($be['length'] ?? 0), 'passingTime' => (int) ($be['passingTime'] ?? 0), 'column' => 'b' . $i];
                    }
                }
            }

            $cells = [];
            $picks = [];
            foreach ($fields as $id => $f) {
                $raw = trim((string) ($team['answers'][$id] ?? ''));
                $picks[$id] = ScheduleConflicts::picks($raw);
                $takers = $has(trim((string) $f['fullName']));
                $cell = ['text' => '', 'state' => 'none', 'noStudent' => !$takers, 'flags' => []];
                if (isset($team['notShown'][$id])) {
                    $cell = ['text' => Text::_('COM_REGFORMS_REPORT_CELL_NOT_SHOWN'), 'state' => 'not_shown', 'reason' => (string) $team['notShown'][$id]] + $cell;
                } elseif ($raw === ScheduleValidator::NOT_PARTICIPATING) {
                    $cell = ['text' => $raw, 'state' => 'not_participating'] + $cell;
                } elseif ($picks[$id]) {
                    $cell = ['text' => $single ? implode(', ', $picks[$id]) : self::availabilityText($raw), 'state' => 'picked'] + $cell;
                }
                if ($submitted && !empty($f['required']) && $takers && !isset($team['notShown'][$id]) && !$picks[$id]) {
                    $names = implode(', ', array_column($takers, 'name'));
                    $cell['flags'][] = ['type' => self::MISSING, 'text' => $raw === ScheduleValidator::NOT_PARTICIPATING
                        ? Text::sprintf(count($takers) === 1 ? 'COM_REGFORMS_REPORT_NOT_PARTICIPATING_1' : 'COM_REGFORMS_REPORT_NOT_PARTICIPATING', $f['label'], $names)
                        : Text::sprintf(count($takers) === 1 ? 'COM_REGFORMS_REPORT_NO_TIME_1' : 'COM_REGFORMS_REPORT_NO_TIME', $f['label'], $names)];
                }
                $cells['f' . $id] = $cell;
            }
            foreach ($blockEvents as $i => $be) {
                $times = array_column(array_filter($blocks, fn ($b) => $b['column'] === 'b' . $i), 'startTime');
                $cells['b' . $i] = ['text' => implode(', ', $times), 'state' => $times ? 'block' : 'none',
                    'noStudent' => !$has(trim((string) ($be['fullName'] ?? ''))), 'flags' => []];
            }

            // Overlaps and passing-time clashes, on both cells they involve
            $lines = [];
            $byStudent = [];
            foreach (ScheduleConflicts::clashes($fields, $picks, $students, $blocks, $single) as $clash) {
                $type = $clash['gap'] < 0 ? ($clash['allowed'] ? self::CONFLICT_ACCEPTED : self::CONFLICT) : self::PASSING;
                $text = ScheduleConflicts::describeClash($clash, $fields);
                foreach ([$clash['a'], $clash['b']] as $place) {
                    $col = $place['kind'] === 'pick' ? 'f' . $place['field'] : $blocks[$place['index']]['column'];
                    $cells[$col]['flags'][] = ['type' => $type, 'text' => $text];
                }
                $lines[] = ['type' => $type, 'text' => $text];
                foreach ($clash['studentKeys'] as $k) {
                    $byStudent[$k][] = $text;
                }
            }
            // The pair rule (Phase 13a): a warning on the cell of the paired question, whoever moved last
            foreach ($pairBreaks[TeamList::key((string) $team['number'])] ?? [] as $b) {
                if (isset($cells['f' . $b['fieldId']])) {
                    $cells['f' . $b['fieldId']]['flags'][] = ['type' => self::PAIR_RULE, 'text' => $b['text'], 'count' => !empty($b['count'])];
                }
            }
            foreach ($cells as $cell) {
                foreach ($cell['flags'] as $flag) {
                    if ($flag['type'] === self::MISSING || $flag['type'] === self::PAIR_RULE) {
                        $lines[] = $flag;
                    }
                }
            }
            usort($lines, fn ($a, $b) => array_search($a['type'], self::FLAGS, true) <=> array_search($b['type'], self::FLAGS, true));
            $count = array_fill_keys(self::FLAGS, 0);
            foreach ($lines as $line) {
                $count[$line['type']]++;
                $totals[$line['type']] += ($line['count'] ?? true) ? 1 : 0;   // a pair-rule break is on both teams: counted once
            }

            $rows[] = ['number' => (string) $team['number'], 'label' => $team['label'] ?? null, 'entryId' => $submitted ? (int) $team['entryId'] : null,
                'studentCount' => count($students), 'cells' => $cells, 'lines' => $lines, 'flags' => $count];

            foreach ($students as $k => $st) {
                $mine = array_map('trim', $st['events'] ?? []);
                $out = [];
                foreach ($columns as $key => $col) {
                    if (!in_array($col['fullName'], $mine, true)) {
                        $out[$key] = '';
                    } elseif ($cells[$key]['text'] !== '') {
                        $out[$key] = $cells[$key]['text'];
                    } elseif ($col['kind'] === 'block') {
                        $out[$key] = Text::_('COM_REGFORMS_REPORT_CELL_NOT_SCHEDULED');
                    } else {
                        $out[$key] = Text::_($submitted ? 'COM_REGFORMS_REPORT_CELL_NO_TIME' : 'COM_REGFORMS_REPORT_CELL_NOT_SUBMITTED');
                    }
                }
                $studentRows[] = ['number' => (string) $team['number'], 'label' => $team['label'] ?? null, 'name' => (string) $st['name'],
                    'cells' => $out, 'lines' => $byStudent[$k] ?? []];
            }
        }

        return ['columns' => $columns, 'teams' => $rows, 'students' => $studentRows, 'totals' => $totals];
    }

    /** An availability answer as text: "Sat 09:00 Preferred, Sat 09:30 If needed" (times marked not available left out). */
    public static function availabilityText(string $answer): string
    {
        $out = [];
        foreach (array_map('trim', explode('|', $answer)) as $part) {
            $colon = strrpos($part, ':');
            $state = $colon === false ? '' : trim(substr($part, $colon + 1));
            if (isset(self::STATES[$state])) {
                $out[] = trim(substr($part, 0, $colon)) . ' ' . Text::_(self::STATES[$state]);
            }
        }

        return implode(', ', $out);
    }

    /**
     * The report as CSV rows, one per team: team number, the team field (when given), whether the self-schedule form
     * was submitted, a column per event, the flags.
     *
     * @param ?string $labelTitle the team field's label, or null for no team field column
     */
    public static function teamsCsv(array $report, ?string $labelTitle): array
    {
        $rows = [array_merge([Text::_('COM_REGFORMS_REPORT_CSV_TEAM_NUMBER')], $labelTitle !== null ? [$labelTitle] : [], [Text::_('COM_REGFORMS_REPORT_CSV_SELF_SCHEDULE')],
            self::headers($report['columns']), [Text::_('COM_REGFORMS_REPORT_CSV_FLAGS')])];
        foreach ($report['teams'] as $t) {
            $rows[] = array_merge([$t['number']], $labelTitle !== null ? [(string) $t['label']] : [],
                [Text::_($t['entryId'] ? 'COM_REGFORMS_REPORT_CSV_SUBMITTED' : 'COM_REGFORMS_REPORT_CELL_NOT_SUBMITTED')],
                array_values(array_map(fn ($c) => $c['text'], $t['cells'])), [implode('; ', array_column($t['lines'], 'text'))]);
        }

        return $rows;
    }

    /** The report as CSV rows, one per student: the team, the student, their time in each of their events, their clashes. */
    public static function studentsCsv(array $report, ?string $labelTitle): array
    {
        $rows = [array_merge([Text::_('COM_REGFORMS_REPORT_CSV_TEAM_NUMBER')], $labelTitle !== null ? [$labelTitle] : [], [Text::_('COM_REGFORMS_REPORT_CSV_STUDENT')],
            self::headers($report['columns']), [Text::_('COM_REGFORMS_REPORT_CSV_FLAGS')])];
        foreach ($report['students'] as $s) {
            $rows[] = array_merge([$s['number']], $labelTitle !== null ? [(string) $s['label']] : [], [$s['name']], array_values($s['cells']), [implode('; ', $s['lines'])]);
        }

        return $rows;
    }

    /** Column headers: the question's label; a block event's name with "(block event)". */
    private static function headers(array $columns): array
    {
        return array_values(array_map(fn ($c) => $c['kind'] === 'block' ? $c['title'] . ' (block event)' : $c['title'], $columns));
    }
}
