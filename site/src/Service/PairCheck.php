<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Database\DatabaseInterface;

/**
 * The pair rule on stored entries and on the public page (plan Phase 13a; the rule itself is PairRule, the settings
 * PairConfig). A team is the entry holding the schedule's team number (first by id when entered twice, as the solver);
 * its pick is that of its latest entry of the self-schedule form (as the solver and the report read it). Test entries
 * count only while the tournament is a draft. Single selection only: availability answers are not placements.
 *
 * Read by: the page's schedule context (the partner's pick and the rule), the server check on submit, edit and CSV
 * import, the Schedule report's Pair rule flag and the Submissions page's Problems. Rules: tech_docs/FRONTEND.md
 * "Paired events".
 */
final class PairCheck
{
    /** @var array<int, array> form id => teams() */
    private array $teams = [];

    public function __construct(private DatabaseInterface $db)
    {
    }

    /** The posted confirmations of pair-rule breaks: "fieldId|time" strings (at most 200). @return string[] */
    public static function acceptedFrom(array $data): array
    {
        $list = $data['accepted_pair_breaks'] ?? [];
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($k) => is_string($k) ? substr($k, 0, 100) : '', array_slice($list, 0, 200)), 'strlen'));
    }

    /** The pair settings that apply to form $formDef: null when nothing is paired (or the form is not single selection). */
    public static function settingsOf(object $formDef): ?array
    {
        $config = ScheduleValidator::scheduleConfigOf($formDef);
        $pairing = PairConfig::of($config);
        if (!$pairing['pairs'] || !$pairing['fieldIds'] || ($config['variant'] ?? 'single_select') !== 'single_select') {
            return null;
        }

        return $pairing + ['teamFieldId' => (int) ($config['fieldRefs']['teamNumberFieldId'] ?? 0)];
    }

    /**
     * The other team of each pair team $team is in, with this team's role.
     *
     * @return array<int, array{partner: string, role: string}> role: 'main' or 'alternate' (this team's)
     */
    public static function partnersOf(array $pairing, string $team): array
    {
        $key = TeamList::key($team);
        $out = [];
        if ($key === '') {
            return $out;
        }
        foreach ($pairing['pairs'] as $p) {
            if (TeamList::key($p['main']) === $key && TeamList::key($p['alternate']) !== '') {
                $out[] = ['partner' => $p['alternate'], 'role' => 'main'];
            } elseif (TeamList::key($p['alternate']) === $key && TeamList::key($p['main']) !== '') {
                $out[] = ['partner' => $p['main'], 'role' => 'alternate'];
            }
        }

        return $out;
    }

    /**
     * The teams of a self-schedule form: team key => ['label' => the team as people read it ("team 30", or the
     * multi-column row), 'division' => division entry id, 'entry' => latest self-schedule entry id or null, 'picks' => fieldId =>
     * start time ("Sat 10:40"), for the paired questions].
     */
    public function teams(object $formDef, array $pairing): array
    {
        $formId = (int) $formDef->id;
        if (isset($this->teams[$formId])) {
            return $this->teams[$formId];
        }
        $db = $this->db;
        $teamFieldId = (int) ($pairing['teamFieldId'] ?? 0);
        $out = [];
        if (!$teamFieldId) {
            return $this->teams[$formId] = $out;
        }
        $draft = (string) $db->setQuery($db->getQuery(true)->select($db->quoteName('status'))->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . (int) $formDef->tournament_id))->loadResult() === TournamentStatus::DRAFT;
        $query = $db->getQuery(true)
            ->select(['s.id', 'v.value'])
            ->from($db->quoteName('#__regforms_submission_values', 'v'))
            ->join('INNER', $db->quoteName('#__regforms_submissions', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('v.submission_id'))
            ->where($db->quoteName('v.field_id') . ' = ' . $teamFieldId)
            ->where($db->quoteName('s.tournament_id') . ' = ' . (int) $formDef->tournament_id)
            ->order($db->quoteName('s.id'));
        if (!$draft) {
            $query->where($db->quoteName('s.is_test') . ' = 0');
        }
        $keys = new TeamKeys($db);
        $keyOfDivisionEntry = [];
        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
            $number = $keys->of($teamFieldId, (string) $row->value);
            $key = TeamList::key($number);
            if ($key === '' || isset($out[$key])) {
                continue;   // no number, or entered twice: the first entry is the team
            }
            $text = $keys->table($teamFieldId) !== null ? $keys->text($teamFieldId, (string) $row->value) : '';
            $out[$key] = ['label' => $text !== '' ? $text : 'team ' . $number, 'division' => (int) $row->id, 'entry' => null, 'picks' => []];
            $keyOfDivisionEntry[(int) $row->id] = $key;
        }
        if ($keyOfDivisionEntry) {
            $entryOf = [];
            foreach (array_chunk(array_keys($keyOfDivisionEntry), 1000) as $chunk) {
                foreach ($db->setQuery($db->getQuery(true)
                    ->select($db->quoteName(['id', 'parent_submission_id']))
                    ->from($db->quoteName('#__regforms_submissions'))
                    ->where($db->quoteName('form_definition_id') . ' = ' . $formId)
                    ->whereIn($db->quoteName('parent_submission_id'), $chunk)
                    ->order([$db->quoteName('created') . ' DESC', $db->quoteName('id') . ' DESC']))->loadObjectList() ?: [] as $row) {
                    $key = $keyOfDivisionEntry[(int) $row->parent_submission_id];
                    if ($out[$key]['entry'] === null) {
                        $out[$key]['entry'] = (int) $row->id;
                        $entryOf[(int) $row->id] = $key;
                    }
                }
            }
            if ($entryOf && $pairing['fieldIds']) {
                foreach (array_chunk(array_keys($entryOf), 1000) as $chunk) {
                    foreach ($db->setQuery($db->getQuery(true)
                        ->select($db->quoteName(['submission_id', 'field_id', 'value']))
                        ->from($db->quoteName('#__regforms_submission_values'))
                        ->whereIn($db->quoteName('submission_id'), $chunk)
                        ->whereIn($db->quoteName('field_id'), $pairing['fieldIds']))->loadObjectList() ?: [] as $row) {
                        $pick = ScheduleConflicts::picks((string) $row->value)[0] ?? null;
                        if ($pick !== null) {
                            $out[$entryOf[(int) $row->submission_id]]['picks'][(int) $row->field_id] = $pick;
                        }
                    }
                }
            }
        }

        return $this->teams[$formId] = $out;
    }

    /**
     * For the page: what the rule means for team $team in paired question $fieldId — one item per pair it is in, with
     * the partner as people read it and its stored pick ([] when the question is not paired or the team is in no pair).
     *
     * @return array<int, array{role: string, partner: string, partnerTime: ?string, partnerStart: ?int, partnerEnd: ?int}>
     */
    public function forPage(object $formDef, int $fieldId, string $team, int $length): array
    {
        $pairing = self::settingsOf($formDef);
        if ($pairing === null || !in_array($fieldId, $pairing['fieldIds'], true)) {
            return [];
        }
        $teams = $this->teams($formDef, $pairing);
        $out = [];
        $keys = new TeamKeys($this->db);
        $teamFieldId = (int) ($pairing['teamFieldId'] ?? 0);
        foreach (self::partnersOf($pairing, $team) as $p) {
            $partner = $teams[TeamList::key($p['partner'])] ?? null;
            $time = $partner['picks'][$fieldId] ?? null;
            $start = $time !== null ? ScheduleConflicts::minutes($time) : null;
            // A partner not registered yet: its row of a multi-column team field (13b step 4), else "team <number>"
            $row = $partner === null && $keys->table($teamFieldId) !== null ? $keys->text($teamFieldId, $p['partner']) : '';
            $label = $partner['label'] ?? ($row !== '' && $row !== $p['partner'] ? $row : 'team ' . $p['partner']);
            $out[] = ['role' => $p['role'], 'partner' => $label, 'partnerTime' => $time,
                'partnerStart' => $start, 'partnerEnd' => $start !== null ? $start + $length : null];
        }

        return $out;
    }

    /**
     * The server check (submit, edit, import): a new or changed pick in a paired question must follow the rule with the
     * partner's stored pick. A break is refused when coaches may not break the rule, and otherwise when it was not
     * confirmed ($accepted: "fieldId|time"; null = an admin's import, where every break counts as confirmed). Picks
     * stored before are not checked again (as for capacity and conflicts).
     *
     * @param array $values   fieldId => normalised answer of this entry
     * @param array $previous fieldId => stored answer ([] for a new entry)
     * @throws ValidationException
     */
    public function check(array $values, object $formDef, array $fieldDefs, int $parentSubmissionId, array $previous, ?array $accepted): void
    {
        $pairing = self::settingsOf($formDef);
        if ($pairing === null) {
            return;
        }
        $changed = [];
        foreach ($pairing['fieldIds'] as $id) {
            $pick = ScheduleConflicts::picks((string) ($values[$id] ?? ''))[0] ?? null;
            if ($pick !== null && !in_array($pick, ScheduleConflicts::picks((string) ($previous[$id] ?? '')), true)) {
                $changed[$id] = $pick;
            }
        }
        if (!$changed) {
            return;
        }
        $team = (new ScheduleValidator($this->db))->teamContext($parentSubmissionId, ScheduleValidator::scheduleConfigOf($formDef))['team'];
        $teams = $this->teams($formDef, $pairing);
        foreach ($changed as $id => $pick) {
            $length = (int) ($fieldDefs[$id]->config['length'] ?? 0);
            $label = (string) ($fieldDefs[$id]->label ?? '');
            $start = ScheduleConflicts::minutes($pick);
            foreach (self::partnersOf($pairing, $team) as $p) {
                $partner = $teams[TeamList::key($p['partner'])] ?? null;
                $theirs = $partner['picks'][$id] ?? null;
                if ($theirs === null) {
                    continue;   // whichever team picks first is free
                }
                $other = ScheduleConflicts::minutes($theirs);
                [$m, $a] = $p['role'] === 'main' ? [$start, $other] : [$other, $start];
                if (PairRule::allowed($m, $m + $length, $a, $a + $length, $length, $pairing['allow'])) {
                    continue;
                }
                $what = '"' . $label . '" at ' . $pick . ' breaks the pair rule with ' . $partner['label'] . ' (' . $theirs . ', paired event)';
                if (!$pairing['coachesMayBreak']) {
                    throw new ValidationException($what . '. Choose another time.');
                }
                if ($accepted !== null && !in_array($id . '|' . $pick, $accepted, true)) {
                    throw new ValidationException($what . '. It was not confirmed: reload the page, check the times and submit again.');
                }
            }
        }
    }

    /**
     * The stored picks that break the rule in a form (the report's Pair rule flag, the Submissions page's Problems):
     * one item per pair and paired question, on both teams.
     *
     * @return array<int, array{fieldId: int, main: string, alternate: string, mainEntry: ?int, altEntry: ?int, text: string}>
     */
    public function breaksOfForm(object $formDef, array $labels, array $lengths): array
    {
        $pairing = self::settingsOf($formDef);
        if ($pairing === null) {
            return [];
        }
        $teams = $this->teams($formDef, $pairing);
        $out = [];
        foreach ($pairing['pairs'] as $p) {
            $main = $teams[TeamList::key($p['main'])] ?? null;
            $alt = $teams[TeamList::key($p['alternate'])] ?? null;
            if ($main === null || $alt === null || TeamList::key($p['main']) === TeamList::key($p['alternate'])) {
                continue;
            }
            foreach ($pairing['fieldIds'] as $id) {
                $mt = $main['picks'][$id] ?? null;
                $at = $alt['picks'][$id] ?? null;
                if ($mt === null || $at === null) {
                    continue;
                }
                $length = (int) ($lengths[$id] ?? 0);
                [$m, $a] = [ScheduleConflicts::minutes($mt), ScheduleConflicts::minutes($at)];
                $scenario = PairRule::scenario($m, $m + $length, $a, $a + $length, $length);
                if (!empty($pairing['allow'][$scenario])) {
                    continue;
                }
                $out[] = ['fieldId' => $id, 'main' => TeamList::key($p['main']), 'alternate' => TeamList::key($p['alternate']),
                    'mainEntry' => $main['entry'], 'altEntry' => $alt['entry'],
                    'text' => '"' . ($labels[$id] ?? $id) . '": main ' . $main['label'] . ' at ' . $mt . ', alternate ' . $alt['label'] . ' at ' . $at
                        . ' (' . PairRule::describe($scenario) . ', not allowed)'];
            }
        }

        return $out;
    }

    /**
     * breaksOfForm() of every self-schedule form of a tournament with pair settings, by the entries they are on
     * (each break on both teams' entries). @return array<int, string[]> entry id => texts
     */
    public function breaksOfTournament(int $tournamentId): array
    {
        $db = $this->db;
        $out = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'tournament_id', 'schedule_config']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
            ->where($db->quoteName('schedule_config') . ' IS NOT NULL'))->loadObjectList() ?: [] as $formDef) {
            if (self::settingsOf($formDef) === null) {
                continue;
            }
            [$labels, $lengths] = $this->questionsOf((int) $formDef->id);
            foreach ($this->breaksOfForm($formDef, $labels, $lengths) as $b) {
                foreach (array_filter([$b['mainEntry'], $b['altEntry']]) as $entry) {
                    $out[$entry][] = $b['text'];
                }
            }
        }

        return $out;
    }

    /** The SCHEDULE questions of a form: [id => label, id => length]. */
    public function questionsOf(int $formId): array
    {
        $db = $this->db;
        $labels = $lengths = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'label', 'field_config']))
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . ' = ' . $formId)
            ->where($db->quoteName('field_type') . ' = ' . $db->quote('SCHEDULE')))->loadObjectList() ?: [] as $f) {
            $labels[(int) $f->id] = (string) $f->label;
            $lengths[(int) $f->id] = (int) ((json_decode((string) $f->field_config, true) ?: [])['length'] ?? 0);
        }

        return [$labels, $lengths];
    }
}
