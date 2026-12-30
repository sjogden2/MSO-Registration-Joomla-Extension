<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

/**
 * What the Submissions page shows about a division's entries (plan Phase 7, U3/U4/U6): one column per linked
 * form, the expected teams (the options of the division's team field) and the stats panel. Joomla-free: the
 * model loads the tournament's forms and entries once. Rules: tech_docs/ADMIN.md, "Submissions View".
 */
final class SubmissionOverview
{
    /** @var array<int, int[]> form id => child form ids, in the order given */
    private array $childForms = [];

    /** @var array<int, int[]> entry id => child entry ids */
    private array $childEntries = [];

    /**
     * @param array<int, array{parent: int, type: string, title: string}> $forms   id => form, in display order
     * @param array<int, array{form: int, parent: int, test: bool}>        $entries id => entry
     */
    public function __construct(private array $forms, private array $entries)
    {
        foreach ($forms as $id => $form) {
            if ($form['parent']) {
                $this->childForms[$form['parent']][] = $id;
            }
        }
        foreach ($entries as $id => $entry) {
            if ($entry['parent']) {
                $this->childEntries[$entry['parent']][] = $id;
            }
        }
    }

    /**
     * The linked forms beneath $formId, depth first. single: an entry of $formId has at most one (every form
     * between them is linked), so the cell is Submitted / Missing rather than a count.
     *
     * @return array<int, array{id: int, title: string, single: bool}>
     */
    public function linkedForms(int $formId, bool $single = true): array
    {
        $out = [];
        foreach ($this->childForms[$formId] ?? [] as $id) {
            $form = $this->forms[$id];
            $isLinked = $form['type'] === 'linked';
            if ($isLinked) {
                $out[] = ['id' => $id, 'title' => $form['title'], 'single' => $single];
            }
            array_push($out, ...$this->linkedForms($id, $single && $isLinked));
        }

        return $out;
    }

    /**
     * For each linked form beneath the entry's form: how many entries of its parent form there are under (or
     * at) the entry, and how many of those have one. $countTests false leaves test entries out.
     *
     * @return array<int, array{done: int, expected: int}> linked form id => counts
     */
    public function linkedCounts(int $entryId, bool $countTests = true): array
    {
        $entry = $this->entries[$entryId] ?? null;
        if ($entry === null) {
            return [];
        }
        // Entries per form under the entry, and which parents have a linked entry
        $perForm = [];
        $hasChild = [];
        $walk = function (int $id) use (&$walk, &$perForm, &$hasChild, $countTests): void {
            $e = $this->entries[$id];
            if (!$countTests && $e['test']) {
                return;
            }
            $perForm[$e['form']][] = $id;
            if ($e['parent']) {
                $hasChild[$e['form']][$e['parent']] = true;
            }
            foreach ($this->childEntries[$id] ?? [] as $child) {
                $walk($child);
            }
        };
        $walk($entryId);

        $counts = [];
        foreach ($this->linkedForms($entry['form']) as $linked) {
            $parents = $perForm[$this->forms[$linked['id']]['parent']] ?? [];
            $done = 0;
            foreach ($parents as $parentId) {
                $done += isset($hasChild[$linked['id']][$parentId]) ? 1 : 0;
            }
            $counts[$linked['id']] = ['done' => $done, 'expected' => count($parents)];
        }

        return $counts;
    }

    /**
     * The entries that should have an entry of the linked form and have none (reminders, U8): the entries of its
     * parent form, in id order, each with its division entry. $countTests false leaves test entries out (also those
     * beneath a test entry).
     *
     * @return array<int, int> entry id => division entry id
     */
    public function missing(int $linkedFormId, bool $countTests): array
    {
        $parentForm = $this->forms[$linkedFormId]['parent'] ?? 0;
        if (!$parentForm || ($this->forms[$linkedFormId]['type'] ?? '') !== 'linked') {
            return [];
        }
        $has = [];
        foreach ($this->entries as $e) {
            if ($e['form'] === $linkedFormId && $e['parent']) {
                $has[$e['parent']] = true;
            }
        }
        $out = [];
        foreach ($this->entries as $id => $e) {
            if ($e['form'] !== $parentForm || isset($has[$id])) {
                continue;
            }
            [$divisionEntryId, $test] = $this->divisionEntryOf($id);
            if ($countTests || !$test) {
                $out[$id] = $divisionEntryId;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The division entry above an entry (itself for a division entry), and whether it or one above it is a test entry.
     *
     * @return array{0: int, 1: bool}
     */
    public function divisionEntryOf(int $entryId): array
    {
        $test = false;
        for ($id = $entryId, $seen = []; isset($this->entries[$id]) && !isset($seen[$id]); $id = $this->entries[$id]['parent']) {
            $seen[$id] = true;
            $test = $test || $this->entries[$id]['test'];
            if (!$this->entries[$id]['parent']) {
                return [$id, $test];
            }
        }

        return [$entryId, $test];
    }

    /** Entries directly beneath the entry in its sub-forms (the Sub-forms column) */
    public function subFormCount(int $entryId): int
    {
        return count(array_filter($this->childEntries[$entryId] ?? [],
            fn ($id) => ($this->forms[$this->entries[$id]['form']]['type'] ?? '') === 'sub_form'));
    }

    /**
     * The division table's rows when the form has a team field: every expected team in option order (a row per
     * entry, or one "not registered" row), then the entries whose answer is not an option. Entries keep the
     * order given within a team. counted false = a test entry outside a draft: shown, registers nothing.
     *
     * @param string[]                                    $options the team field's options
     * @param array<int, array{0: string, 1: bool}>       $entries entry id => [answer, counted]
     * @return array<int, array{entry: ?int, team: string, status: string}>
     *         status: registered | duplicate | not_registered | test | not_on_list
     */
    public static function teamRows(array $options, array $entries): array
    {
        $byTeam = [];
        $notOnList = [];
        $known = array_flip(array_map('strval', $options));
        foreach ($entries as $id => [$answer, $counted]) {
            $answer = (string) $answer;
            if (isset($known[$answer])) {
                $byTeam[$answer][] = [$id, $counted];
            } else {
                $notOnList[] = ['entry' => $id, 'team' => $answer, 'status' => $counted ? 'not_on_list' : 'test'];
            }
        }

        $rows = [];
        $seen = [];
        foreach ($options as $team) {
            $team = (string) $team;
            if (isset($seen[$team])) {
                continue;
            }
            $seen[$team] = true;
            $list = $byTeam[$team] ?? [];
            $counted = count(array_filter($list, fn ($e) => $e[1]));
            if ($counted === 0) {
                $rows[] = ['entry' => null, 'team' => $team, 'status' => 'not_registered'];
            }
            foreach ($list as [$id, $isCounted]) {
                $rows[] = ['entry' => $id, 'team' => $team,
                    'status' => !$isCounted ? 'test' : ($counted > 1 ? 'duplicate' : 'registered')];
            }
        }

        return array_merge($rows, $notOnList);
    }

    /**
     * The stats panel of a division. teams (null without a team field): expected = options, registered = options
     * with an entry, duplicates = options with more than one, notOnList = entries whose answer is no option.
     * Per linked form: done / expected entries over all counted division entries, and complete / withExpected = division
     * entries with at least one expected that have them all.
     *
     * @param array|null $teamRows teamRows() of the form, or null without a team field
     */
    public function stats(int $divisionFormId, bool $countTests, ?array $teamRows): array
    {
        $divisionEntryIds = array_keys(array_filter($this->entries,
            fn ($e) => $e['form'] === $divisionFormId && !$e['parent'] && ($countTests || !$e['test'])));

        $linked = [];
        foreach ($this->linkedForms($divisionFormId) as $form) {
            $linked[$form['id']] = $form + ['done' => 0, 'expected' => 0, 'complete' => 0, 'withExpected' => 0];
        }
        foreach ($divisionEntryIds as $divisionEntryId) {
            foreach ($this->linkedCounts($divisionEntryId, $countTests) as $formId => $c) {
                $linked[$formId]['done'] += $c['done'];
                $linked[$formId]['expected'] += $c['expected'];
                if ($c['expected'] > 0) {
                    $linked[$formId]['withExpected']++;
                    $linked[$formId]['complete'] += $c['done'] === $c['expected'] ? 1 : 0;
                }
            }
        }

        $teams = null;
        if ($teamRows !== null) {
            $teams = ['expected' => 0, 'registered' => 0, 'duplicates' => 0, 'notOnList' => 0];
            $perTeam = [];
            foreach ($teamRows as $row) {
                if ($row['status'] === 'not_on_list') {
                    $teams['notOnList']++;
                    continue;
                }
                $perTeam[$row['team']] ??= 0;
                if (in_array($row['status'], ['registered', 'duplicate'], true)) {
                    $perTeam[$row['team']]++;
                }
            }
            $teams['expected'] = count($perTeam);
            $teams['registered'] = count(array_filter($perTeam));
            $teams['duplicates'] = count(array_filter($perTeam, fn ($n) => $n > 1));
        }

        return ['entries' => count($divisionEntryIds), 'teams' => $teams, 'linked' => array_values($linked)];
    }
}
