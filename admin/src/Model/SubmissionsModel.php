<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Component\Regforms\Administrator\Service\FormRoles;
use Joomla\Component\Regforms\Administrator\Service\SubmissionOverview;
use Joomla\Component\Regforms\Administrator\Service\SubmissionProblems;
use Joomla\Component\Regforms\Administrator\Service\TeamField;
use Joomla\Component\Regforms\Site\Service\Answers;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\Component\Regforms\Site\Service\EmailLog;
use Joomla\Component\Regforms\Site\Service\EmailState;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\PairCheck;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Component\Regforms\Site\Service\ShownAnswers;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Component\Regforms\Site\Service\ValueWriter;
use Joomla\Database\QueryInterface;

class SubmissionsModel extends ListModel
{
    public function __construct($config = [])
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [
                'id', 'a.id',
                'uuid', 'a.uuid',
                'tournament_id', 'a.tournament_id',
                'form_definition_id', 'a.form_definition_id',
                'status', 'a.status',
                'created', 'a.created',
                'modified', 'a.modified',
            ];
        }

        parent::__construct($config);
    }

    protected function getListQuery(): QueryInterface
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true);

        $query->select('a.*')
            ->from($db->quoteName('#__regforms_submissions', 'a'))
            ->select($db->quoteName('t.title', 'tournament_title'))
            ->join('LEFT', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('a.tournament_id'))
            ->select($db->quoteName('fd.relationship_type'))
            ->select($db->quoteName('fd.title', 'form_title'))
            ->join('LEFT', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('a.form_definition_id'));

        // Count child submissions
        $subQuery = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_submissions', 'cs'))
            ->where($db->quoteName('cs.parent_submission_id') . ' = ' . $db->quoteName('a.id'));
        $query->select('(' . $subQuery . ') AS child_count');

        // Filter by tournament
        $tournamentId = $this->getState('filter.tournament_id');
        if ($tournamentId) {
            $query->where($db->quoteName('a.tournament_id') . ' = ' . (int) $tournamentId);
        }

        // Filter by form definition
        $formDefId = $this->getState('filter.form_definition_id');
        if ($formDefId) {
            $query->where($db->quoteName('a.form_definition_id') . ' = ' . (int) $formDefId);
        }

        // Filter by relationship type
        $relType = $this->getState('filter.relationship_type');
        if ($relType) {
            $query->where($db->quoteName('fd.relationship_type') . ' = ' . $db->quote($relType));
        }

        // Filter by status
        $status = $this->getState('filter.status');
        if ($status) {
            $query->where($db->quoteName('a.status') . ' = ' . $db->quote($status));
        }

        // Search by UUID or email
        $search = $this->getState('filter.search');
        if (!empty($search)) {
            $search = $db->quote('%' . $db->escape($search, true) . '%');
            $query->where('(' . $db->quoteName('a.uuid') . ' LIKE ' . $search .
                ' OR ' . $db->quoteName('a.submitted_by_email') . ' LIKE ' . $search . ')');
        }

        $orderCol = $this->state->get('list.ordering', 'a.created');
        $orderDir = $this->state->get('list.direction', 'DESC');
        $query->order($db->escape($orderCol) . ' ' . $db->escape($orderDir));

        return $query;
    }

    // ──────────────────────────────────────────────────────────────
    // Tournament summaries (landing page)
    // ──────────────────────────────────────────────────────────────

    /**
     * Get all tournaments with division-entry counts for the landing page.
     */
    public function getTournamentSummaries(): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('t.*')
            ->from($db->quoteName('#__regforms_tournaments', 't'));

        // Count division entries (parent_submission_id IS NULL)
        $subQuery = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->where($db->quoteName('s.tournament_id') . ' = ' . $db->quoteName('t.id'))
            ->where($db->quoteName('s.parent_submission_id') . ' IS NULL');
        $query->select('(' . $subQuery . ') AS division_entry_count');

        // Hidden tournaments only with "Show hidden tournaments" on (N29)
        if (!\Joomla\Component\Regforms\Administrator\Helper\RegformsHelper::showHidden()) {
            $query->where($db->quoteName('t.status') . ' != ' . $db->quote(\Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN));
        }

        $query->order($db->quoteName('t.created') . ' DESC');

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    // ──────────────────────────────────────────────────────────────
    // Hierarchical submission data (tournament view + AJAX)
    // ──────────────────────────────────────────────────────────────

    /**
     * The tournament's divisions in order, with their number of entries (the Submissions page's tabs).
     *
     * @return array<int, object{id: int, title: string, team_field_id: ?int, entries: int}>
     */
    public function getDivisionForms(int $tournamentId): array
    {
        $db = $this->getDatabase();
        $count = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->where($db->quoteName('s.form_definition_id') . ' = ' . $db->quoteName('fd.id'));

        return $db->setQuery($db->getQuery(true)
            ->select(['fd.id', 'fd.title', 'fd.team_field_id', '(' . $count . ') AS ' . $db->quoteName('entries')])
            ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
            ->where($db->quoteName('fd.tournament_id') . ' = ' . $tournamentId)
            ->where($db->quoteName('fd.relationship_type') . ' = ' . $db->quote('division'))
            ->order($db->quoteName('fd.sort_order') . ' ASC, ' . $db->quoteName('fd.id') . ' ASC'))->loadObjectList() ?: [];
    }

    /** SubmissionOverview of each tournament, loaded once per request */
    private array $overviews = [];

    /** The tournament's forms and entries, for the linked-form columns, the stats and reminders (SubmissionOverview). */
    public function overview(int $tournamentId): SubmissionOverview
    {
        if (isset($this->overviews[$tournamentId])) {
            return $this->overviews[$tournamentId];
        }
        $db = $this->getDatabase();
        $forms = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'parent_form_id', 'relationship_type', 'title'])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
            ->order($db->quoteName('sort_order') . ' ASC, ' . $db->quoteName('id') . ' ASC'))->loadObjectList() ?: [] as $f) {
            $forms[(int) $f->id] = ['parent' => (int) $f->parent_form_id, 'type' => $f->relationship_type, 'title' => $f->title];
        }
        $entries = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'parent_submission_id', 'is_test'])
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId))->loadObjectList() ?: [] as $e) {
            $entries[(int) $e->id] = ['form' => (int) $e->form_definition_id, 'parent' => (int) $e->parent_submission_id, 'test' => (bool) $e->is_test];
        }

        return $this->overviews[$tournamentId] = new SubmissionOverview($forms, $entries);
    }

    /**
     * A division's entries with their answers, one column per linked form beneath it, and — when the form has a
     * team field — every expected team (rows in team order, placeholders for teams without an entry) and the stats.
     * Test entries count in the stats and register a team only while the tournament is a draft.
     *
     * @return array{fields: array, submissions: array, linkedForms: array, rows: array, team: ?array, stats: array}
     */
    public function getDivisionSubmissions(int $tournamentId, int $divisionFormId, bool $countTests): array
    {
        $db = $this->getDatabase();
        $overview = $this->overview($tournamentId);
        $fields = $this->getFormFieldDefs($divisionFormId);
        $linkedForms = $overview->linkedForms($divisionFormId);

        // This division's entries, newest first
        $query = $db->getQuery(true)
            ->select('s.id, s.uuid, s.status, s.is_test, s.created, s.modified, s.submitted_by_email, s.form_definition_id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->where($db->quoteName('s.tournament_id') . ' = ' . (int) $tournamentId)
            ->where($db->quoteName('s.form_definition_id') . ' = ' . (int) $divisionFormId)
            ->where($db->quoteName('s.parent_submission_id') . ' IS NULL')
            ->order($db->quoteName('s.created') . ' DESC, ' . $db->quoteName('s.id') . ' DESC');
        $submissions = $db->setQuery($query)->loadObjectList() ?: [];

        $submissionIds = array_map('intval', array_column($submissions, 'id'));
        $valuesMap = $this->bulkLoadFieldValues($submissionIds);
        $historyCounts = $this->historyCounts($submissionIds);

        // Email log (U8): attempts per entry. Failed and bounced addresses (EmailState): a division row carries those of its
        // entry and of every entry below it
        $emails = (new EmailLog($db))->summary($submissionIds);
        $emailState = (new EmailState($db))->ofTournament($tournamentId);
        $emailItems = [];
        $flaggedEntries = 0;
        $isRow = array_flip($submissionIds);
        foreach ($emailState['entries'] as $entryId => $items) {
            [$divisionEntryId] = $overview->divisionEntryOf($entryId);
            if (isset($isRow[$divisionEntryId])) {
                $emailItems[$divisionEntryId] = array_merge($emailItems[$divisionEntryId] ?? [], $items);
                $flaggedEntries++;
            }
        }
        $emailRows = ['failed' => 0, 'bounced' => 0, 'not-notified' => 0, 'notified' => 0];

        // Schedule conflicts (U10): a team row carries those of the entries below it
        $conflictsBelow = [];
        foreach ((new ScheduleValidator($db))->conflictsOfTournament($tournamentId) as $entryId => $list) {
            [$divisionEntryId] = $overview->divisionEntryOf($entryId);
            if (isset($isRow[$divisionEntryId])) {
                $conflictsBelow[$divisionEntryId] = array_merge($conflictsBelow[$divisionEntryId] ?? [], $list);
            }
        }

        // Pair-rule breaks (Phase 13a): a team row carries those of its self-schedule entry
        $pairBelow = [];
        foreach ((new PairCheck($db))->breaksOfTournament($tournamentId) as $entryId => $texts) {
            [$divisionEntryId] = $overview->divisionEntryOf((int) $entryId);
            if (isset($isRow[$divisionEntryId])) {
                $pairBelow[$divisionEntryId] = array_values(array_unique(array_merge($pairBelow[$divisionEntryId] ?? [], $texts)));
            }
        }

        // Block-event clashes (N8, stored before the refusal): a team row carries those of the entries below it, each
        // named by its first answer (the student)
        $clashesBelow = [];
        $clashes = $this->blockClashesOf($tournamentId);
        $labels = $this->entryLabels(array_keys($clashes));
        foreach ($clashes as $entryId => $list) {
            [$divisionEntryId] = $overview->divisionEntryOf($entryId);
            if (isset($isRow[$divisionEntryId])) {
                foreach ($list as $c) {
                    $clashesBelow[$divisionEntryId][] = SubmissionProblems::clashLine($c, $entryId === $divisionEntryId ? '' : ($labels[$entryId] ?? 'Entry ' . $entryId));
                }
            }
        }

        // Family edits (N40): a team row carries the latest of its entry and the entries below it
        $editedBelow = [];
        foreach ($this->familyEdits(null, $tournamentId) as $entryId => $last) {
            [$divisionEntryId] = $overview->divisionEntryOf((int) $entryId);
            if (isset($isRow[$divisionEntryId]) && ($editedBelow[$divisionEntryId] ?? '') < $last) {
                $editedBelow[$divisionEntryId] = $last;
            }
        }

        // A multi-column team field: its table (one Submissions column per question column) and the entries' cells
        $teamFieldOfForm = (int) $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('team_field_id'))->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('id') . ' = ' . (int) $divisionFormId))->loadResult();
        $teamTable = null;
        foreach ($fields as $field) {
            if ((int) $field->id === $teamFieldOfForm && $field->field_type === MultiColumn::TYPE) {
                $teamTable = MultiColumn::table($field->field_config ?? null);
            }
        }

        $result = [];
        foreach ($submissions as $sub) {
            $values = [];
            foreach ($fields as $field) {
                $values[$field->label] = self::shown($field, (string) ($valuesMap[$sub->id][$field->id] ?? ''), true);
            }
            $result[(int) $sub->id] = [
                'teamCells' => $teamTable !== null ? self::teamCells($teamTable, (string) ($valuesMap[$sub->id][$teamFieldOfForm] ?? '')) : null,
                'id' => (int) $sub->id,
                'uuid' => $sub->uuid,
                'status' => $sub->status,
                'isTest' => (bool) $sub->is_test,
                'created' => $sub->created,
                'modified' => $sub->modified,
                'email' => $sub->submitted_by_email,
                'values' => $values,
                'subFormCount' => $overview->subFormCount((int) $sub->id),
                'linked' => $overview->linkedCounts((int) $sub->id),
                'historyCount' => $historyCounts[(int) $sub->id] ?? 0,
                'emailCount' => $emails[(int) $sub->id]['count'] ?? 0,
                'emailFlag' => $flag = EmailState::flag($emailItems[(int) $sub->id] ?? [], self::emailTime(...)),
                'scheduleConflict' => self::conflictFlag($conflictsBelow[(int) $sub->id] ?? []),
                'blockClash' => $clashesBelow[(int) $sub->id] ?? null,
                'pairRule' => $pairBelow[(int) $sub->id] ?? null,
                'edited' => self::editedFlag($editedBelow[(int) $sub->id] ?? null, true),
            ];
            foreach ($flag['tokens'] ?? [] as $token) {
                $emailRows[$token]++;
            }
        }

        // Team field: its options are the expected teams (TeamField; a stale setting is reported, not used)
        $team = null;
        $rows = array_map(fn ($id) => ['entry' => $id, 'team' => null, 'status' => null], array_keys($result));
        $teamFieldId = $teamFieldOfForm;
        if ($teamFieldId) {
            $field = TeamField::load($db, $teamFieldId);
            $problem = TeamField::problem($field, $divisionFormId);
            $team = ['fieldId' => $teamFieldId, 'label' => $field->label ?? '', 'problem' => $problem, 'columns' => null, 'rowCells' => []];
            if ($problem === null) {
                $answers = [];
                foreach ($result as $id => $sub) {
                    // A multi-column answer is matched by its key; a row the table lost keeps its stored key (Not on the list)
                    $stored = (string) ($valuesMap[$id][$teamFieldId] ?? '');
                    $answers[$id] = [$teamTable !== null ? MultiColumn::keyOf($teamTable, $stored) : $stored, $countTests || !$sub['isTest']];
                }
                if ($teamTable !== null) {
                    $team['columns'] = array_map(fn ($c) => ['id' => $c['id'], 'label' => $c['label'], 'key' => $c['id'] === $teamTable['key']], $teamTable['columns']);
                    foreach ($teamTable['rows'] as $row) {
                        $team['rowCells'][trim((string) ($row[$teamTable['key']] ?? ''))] = self::teamCells($teamTable, MultiColumn::stored($teamTable, $row));
                    }
                }
                $rows = SubmissionOverview::teamRows(TeamField::options($field), $answers);
            }
        }

        return [
            'fields' => $fields,
            'submissions' => $result,
            'linkedForms' => $linkedForms,
            'rows' => $rows,
            'team' => $team,
            'stats' => $overview->stats($divisionFormId, $countTests, ($team && $team['problem'] === null) ? $rows : null)
                + ['emails' => ['entries' => $flaggedEntries, 'rows' => count($emailItems), 'byFilter' => $emailRows,
                    'tournament' => array_map(fn ($i) => $i + ['whenText' => self::emailTime($i['when'])], $emailState['tournament'])]],
        ];
    }

    /**
     * The cells of a multi-column answer by column id, as the Submissions table shows them: the table's current row
     * for its key, else the cells it was stored with (a row the table lost: flagged Not on the list).
     *
     * @return array<int, string>
     */
    private static function teamCells(array $table, string $stored): array
    {
        $row = MultiColumn::resolve($table, $stored)['row'] ?? [];
        $out = [];
        foreach ($table['columns'] as $c) {
            $out[$c['id']] = trim((string) ($row[$c['id']] ?? ''));
        }

        return $out;
    }

    /**
     * One entry for the Submissions side panel (any form: division, sub-form, linked form): its name and where it is
     * (breadcrumbs), its own problems, its answers, its linked forms and its sub-forms' entries. A division entry's
     * problems are those of its row, which the page already has (problems: null). tech_docs/ADMIN.md "Submissions".
     */
    public function getEntry(int $submissionId): array
    {
        $db = $this->getDatabase();
        $load = fn (int $id) => $db->setQuery($db->getQuery(true)
            ->select(['id', 'uuid', 'tournament_id', 'form_definition_id', 'parent_submission_id', 'is_test', 'created', 'modified'])
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('id') . ' = ' . $id))->loadObject();
        $sub = $load($submissionId);
        if (!$sub) {
            throw new \RuntimeException(Text::_('COM_REGFORMS_SUBMISSIONS_ENTRY_GONE'));
        }
        $tournamentId = (int) $sub->tournament_id;
        $forms = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'title', 'parent_form_id', 'relationship_type', 'schedule_config', 'team_field_id'])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId))->loadObjectList() ?: [] as $f) {
            $forms[(int) $f->id] = $f;
        }
        $roles = FormRoles::of(array_values($forms));

        // The path from the division entry down to this one
        $path = [$sub];
        while ((int) $path[0]->parent_submission_id && count($path) < 20) {
            $parent = $load((int) $path[0]->parent_submission_id);
            if (!$parent) {
                break;
            }
            array_unshift($path, $parent);
        }
        $names = [];
        foreach ($path as $i => $e) {
            $names[$i] = $this->entryName($e, $forms[(int) $e->form_definition_id], $names[$i - 1] ?? null);
        }
        $name = $names[count($path) - 1];
        $form = $forms[(int) $sub->form_definition_id];

        $id = (int) $sub->id;
        $overview = $this->overview($tournamentId);
        $clashes = $this->blockClashesOf($tournamentId);
        $own = [
            'scheduleConflict' => self::conflictFlag((new ScheduleValidator($db))->conflictsOfEntries([$id])[$id] ?? []),
            'blockClash' => self::clashLines($clashes[$id] ?? []),
            'pairRule' => ((new PairCheck($db))->breaksOfTournament($tournamentId)[$id] ?? null) ?: null,
            'emailFlag' => EmailState::flag((new EmailState($db))->ofEntries([$id])[$id] ?? [], self::emailTime(...)),
        ];

        $subFormGroups = [];
        $linkedForms = [];
        foreach ($this->getChildFormDefs((int) $form->id) as $childDef) {
            if ($childDef->relationship_type === 'sub_form') {
                $group = $this->buildSubFormGroup($id, $childDef, $overview, $clashes);
                $group['nameLabel'] = $group['fields'][0]['label'] ?? '';
                foreach ($group['entries'] as &$entry) {
                    $entry['ref'] = Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_REF', $entry['name']);
                }
                unset($entry);
                $subFormGroups[] = $group;
            } elseif ($childDef->relationship_type === 'linked') {
                $linked = $this->buildLinkedFormStatus($id, $childDef, $clashes);
                $linked['ref'] = Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_REF_LINKED', $childDef->title, $name['ref']);
                $linkedForms[] = $linked;
            }
        }

        return [
            'id' => $id,
            'uuid' => $sub->uuid,
            'formId' => (int) $form->id,
            'formTitle' => $form->title,
            'relationship' => $form->relationship_type,
            'role' => FormRoles::label($roles[(int) $form->id]),
            'title' => $name['title'],
            'ref' => $name['ref'],
            'eyebrow' => $name['eyebrow'],
            // each entry above this one, division first: [id, title]
            'crumbs' => array_map(fn ($e, $n) => ['id' => (int) $e->id, 'title' => $n['title']], array_slice($path, 0, -1), array_slice($names, 0, -1)),
            'isTest' => (bool) $sub->is_test,
            'created' => self::dateTime($sub->created),
            'modified' => self::dateTime($sub->modified),
            'historyCount' => $this->historyCounts([$id])[$id] ?? 0,
            'emailCount' => (new EmailLog($db))->summary([$id])[$id]['count'] ?? 0,
            'edited' => self::editedFlag($this->familyEdits([$id])[$id] ?? null),
            'problems' => $form->relationship_type === 'division' ? null : SubmissionProblems::of($own, null),
            'answers' => $this->getSubmissionFieldValues($id, (int) $form->id),
            'linkedForms' => $linkedForms,
            'subFormGroups' => $subFormGroups,
        ];
    }

    /**
     * What names an entry (the side panel): title, a reference for sentences (Team Number “23”), and
     * the line above the title. A division entry: its team field's answer (a multi-column one: the whole row as
     * shown), else its first answer; a sub-form entry: its first answer; a linked entry: its form's name.
     *
     * @return array{title: string, ref: string, eyebrow: string}
     */
    private function entryName(object $entry, object $form, ?array $parent): array
    {
        $id = (int) $entry->id;
        if ($form->relationship_type === 'linked') {
            return ['title' => $form->title,
                'ref' => $parent ? Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_REF_LINKED', $form->title, $parent['ref']) : Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_REF', $form->title),
                'eyebrow' => $parent ? Text::sprintf('COM_REGFORMS_SUBMISSIONS_LINKED_TO', $parent['ref']) : $form->title];
        }
        if ($form->relationship_type === 'division' && (int) $form->team_field_id) {
            $field = TeamField::load($this->getDatabase(), (int) $form->team_field_id);
            if ($field && TeamField::problem($field, (int) $form->id) === null) {
                $stored = (string) ($this->bulkLoadFieldValues([$id])[$id][(int) $field->id] ?? '');
                $value = trim($field->field_type === MultiColumn::TYPE ? MultiColumn::text(MultiColumn::table($field->field_config ?? null), $stored) : $stored);
                if ($value !== '') {
                    return ['title' => $value, 'ref' => Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_REF_TEAM', $field->label, $value),
                        'eyebrow' => Text::sprintf('COM_REGFORMS_SUBMISSIONS_EYEBROW_TEAM', $form->title, $field->label)];
                }
            }
        }
        $title = $this->entryLabels([$id])[$id] ?? Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_N', $id);

        return ['title' => $title, 'ref' => Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_REF', $title), 'eyebrow' => $form->title];
    }

    /**
     * Every question of an entry's form in form order (the side panel): label, type, the answer as shown (a
     * multi-column answer as its row; '' when none), whether it changed since first submitted, and the lines the
     * panel shows (none: the panel shows a dash).
     */
    public function getSubmissionFieldValues(int $submissionId, int $formId): array
    {
        $db = $this->getDatabase();

        // Every question of the entry's form in form order, with the entry's answer or none (Answers: a Display only
        // or Write back question has the answer above)
        $answers = (new Answers($db))->forEntry($submissionId);
        $excludeTypes = array_map([$db, 'quote'], SubmissionValidator::DISPLAY_ONLY_TYPES);
        $query = $db->getQuery(true)
            ->select('ff.id, ff.label, ff.field_type, ff.field_config')
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->where($db->quoteName('ff.form_definition_id') . ' = ' . $formId)
            ->where($db->quoteName('ff.field_type') . ' NOT IN (' . implode(',', $excludeTypes) . ')')
            ->order($db->quoteName('ff.sort_order') . ' ASC');
        $rows = $db->setQuery($query)->loadObjectList() ?: [];
        foreach ($rows as $row) {
            $stored = (string) ($answers[(int) $row->id] ?? '');
            $row->value = $stored === '' ? '' : self::shown($row, $stored, true);
        }
        // Answers changed at least once (#81)
        $changed = $db->setQuery($db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName('field_id'))
            ->from($db->quoteName('#__regforms_value_history'))
            ->where($db->quoteName('submission_id') . ' = ' . (int) $submissionId))->loadColumn() ?: [];
        $changed = array_flip(array_map('intval', $changed));
        $fields = [];
        foreach ($rows as $row) {
            $fields[] = ['label' => $row->label, 'type' => $row->field_type, 'value' => $row->value, 'changed' => isset($changed[(int) $row->id]),
                'lines' => self::answerLines($row->field_type, $row->value)];
        }
        return $fields;
    }

    /** How a change was made, as the history list shows it (#81). */
    private const HISTORY_SOURCES = [
        'edit' => 'Public edit link',
        'solver' => 'Schedule Solver Apply',
        'write_back' => 'Write-back',
        'rule' => 'Hidden by a rule',
        'import' => 'Import',
    ];

    /**
     * An entry's answer history, newest first (#81): when, field, before, after, by (how, and the Joomla user if
     * one was logged in). Admin only.
     */
    public function getHistory(int $submissionId): array
    {
        $db = $this->getDatabase();
        $rows = $db->setQuery($db->getQuery(true)
            ->select('h.changed_at, h.old_value, h.new_value, h.source, h.user_id, ff.label, ff.field_type, ff.field_config, u.name AS user_name, fd.title AS via_form')
            ->from($db->quoteName('#__regforms_value_history', 'h'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('h.field_id'))
            ->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('h.user_id'))
            ->join('LEFT', $db->quoteName('#__regforms_submissions', 'vs') . ' ON ' . $db->quoteName('vs.id') . ' = ' . $db->quoteName('h.via_submission_id'))
            ->join('LEFT', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('vs.form_definition_id'))
            ->where($db->quoteName('h.submission_id') . ' = ' . (int) $submissionId)
            ->order($db->quoteName('h.changed_at') . ' DESC, ' . $db->quoteName('h.id') . ' DESC'))->loadObjectList() ?: [];

        return array_map(function ($r) {
            $how = self::HISTORY_SOURCES[$r->source] ?? $r->source;
            if ($r->source === 'write_back' && $r->via_form) {
                $how .= ' from ' . $r->via_form;
            }
            $who = $r->user_id ? ($r->user_name ?? 'User #' . (int) $r->user_id) : null;

            return [
                'when' => $r->changed_at,
                'whenText' => self::dateTime($r->changed_at),
                'field' => $r->label,
                'before' => $r->old_value === null ? null : self::shown($r, (string) $r->old_value),
                'after' => $r->new_value === null ? null : self::shown($r, (string) $r->new_value),
                'by' => $who !== null ? $who . ' · ' . $how : $how,
            ];
        }, $rows);
    }

    /**
     * When each entry was last edited by its family (N40): a history row of source edit without a logged-in user, i.e.
     * a change through the public form after submit. Managers', solver, import, rule and write-back changes are left
     * out (they show in History). Nothing with answer history off.
     *
     * @param int[]|null $submissionIds null: every entry of $tournamentId
     * @return array<int, string> entry id => last edit (UTC)
     */
    private function familyEdits(?array $submissionIds, int $tournamentId = 0): array
    {
        if ($submissionIds === []) {
            return [];
        }
        $db = $this->getDatabase();
        $q = $db->getQuery(true)
            ->select([$db->quoteName('h.submission_id'), 'MAX(' . $db->quoteName('h.changed_at') . ') AS ' . $db->quoteName('last')])
            ->from($db->quoteName('#__regforms_value_history', 'h'))
            ->where($db->quoteName('h.source') . ' = ' . $db->quote(ValueWriter::EDIT))
            ->where($db->quoteName('h.user_id') . ' IS NULL')
            ->group($db->quoteName('h.submission_id'));
        if ($submissionIds === null) {
            $q->join('INNER', $db->quoteName('#__regforms_submissions', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('h.submission_id'))
                ->where($db->quoteName('s.tournament_id') . ' = ' . $tournamentId);
        } else {
            $q->whereIn($db->quoteName('h.submission_id'), array_map('intval', $submissionIds));
        }

        return $db->setQuery($q)->loadAssocList('submission_id', 'last') ?: [];
    }

    /** The Edited chip's data (N40), or null: the last family edit of the entry or one below it, in the admin's time */
    private static function editedFlag(?string $last, bool $below = false): ?array
    {
        return $last === null ? null : ['when' => $last, 'title' => 'Last edited by the family ' . self::emailTime($last)
            . ($below ? ' (this entry or one below it)' : '')];
    }

    /** Number of history rows per submission id (#81). */
    private function historyCounts(array $submissionIds): array
    {
        if (!$submissionIds) {
            return [];
        }
        $db = $this->getDatabase();
        $rows = $db->setQuery($db->getQuery(true)
            ->select([$db->quoteName('submission_id'), 'COUNT(*) AS ' . $db->quoteName('n')])
            ->from($db->quoteName('#__regforms_value_history'))
            ->whereIn($db->quoteName('submission_id'), array_map('intval', $submissionIds))
            ->group($db->quoteName('submission_id')))->loadAssocList('submission_id', 'n') ?: [];

        return array_map('intval', $rows);
    }

    /**
     * Get the full form definition tree for a tournament (for CSV export dialog).
     */
    public function getFormTree(int $tournamentId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id, title, relationship_type, parent_form_id, schedule_config')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->order($db->quoteName('sort_order') . ' ASC');
        $allDefs = $db->setQuery($query)->loadObjectList() ?: [];
        $roles = FormRoles::of($allDefs);
        foreach ($allDefs as $def) {
            $def->role = FormRoles::label($roles[(int) $def->id]);
        }

        // Build tree structure
        $byParent = [];
        foreach ($allDefs as $def) {
            $parentId = (int) ($def->parent_form_id ?: 0);
            $byParent[$parentId][] = $def;
        }

        return $this->buildFormTreeNodes($byParent, 0);
    }

    // ──────────────────────────────────────────────────────────────
    // CSV Export
    // ──────────────────────────────────────────────────────────────

    /**
     * Get flattened submission data for CSV export.
     *
     * Column order: current form fields → linked form fields → sub-form fields (recursive).
     * One row per leaf submission; ancestor values repeated on every row.
     *
     * With $includeMetadata each form's block starts with uuid, parent_uuid (not on divisions), created
     * and modified columns, and the controller writes every column's token as an extra first row
     * (import format: tech_docs/ADMIN.md "CSV export").
     *
     * @return array{columns: array, rows: array}
     *   columns = [{kind, token, formDefId, fieldId, formTitle, fieldLabel}], rows = [index => value]
     */
    public function getExportData(int $tournamentId, array $selectedFormIds = [], bool $includeMetadata = false): array
    {
        $db = $this->getDatabase();

        // Load all form definitions for this tournament
        $query = $db->getQuery(true)
            ->select('fd.id, fd.title, fd.code, fd.relationship_type, fd.parent_form_id, fd.sort_order')
            ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
            ->where($db->quoteName('fd.tournament_id') . ' = ' . (int) $tournamentId)
            ->order($db->quoteName('fd.sort_order') . ' ASC');
        $formDefs = $db->setQuery($query)->loadObjectList() ?: [];

        if (empty($formDefs)) {
            return [];
        }

        // Index form defs
        $formDefById = [];
        $childrenByParent = [];
        foreach ($formDefs as $fd) {
            $formDefById[(int) $fd->id] = $fd;
            $parentId = (int) ($fd->parent_form_id ?: 0);
            $childrenByParent[$parentId][] = $fd;
        }

        // Filter to selected forms (if specified)
        $selectedSet = !empty($selectedFormIds) ? array_flip($selectedFormIds) : null;

        // Build column headers in hierarchical order starting from the divisions
        $columns = [];
        $divisionDefs = $childrenByParent[0] ?? [];
        foreach ($divisionDefs as $divisionDef) {
            $this->buildExportColumns($divisionDef, $childrenByParent, $columns, $selectedSet, $includeMetadata);
        }

        if (empty($columns)) {
            return ['columns' => [], 'rows' => []];
        }

        // Load all fields keyed by form_definition_id
        $allFields = [];
        foreach ($formDefs as $fd) {
            $allFields[(int) $fd->id] = $this->getFormFieldDefs((int) $fd->id);
        }

        // Load all submissions for this tournament
        $query = $db->getQuery(true)
            ->select('s.id, s.uuid, s.status, s.is_test, s.created, s.modified, s.form_definition_id, s.parent_submission_id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->where($db->quoteName('s.tournament_id') . ' = ' . (int) $tournamentId)
            ->order($db->quoteName('s.created') . ' ASC');
        $submissions = $db->setQuery($query)->loadObjectList() ?: [];

        // Load all submission values
        $submissionIds = array_column($submissions, 'id');
        $valueMap = $this->bulkLoadFieldValues($submissionIds);

        // Index submissions
        $subById = [];
        $childrenOf = [];
        foreach ($submissions as $s) {
            $subById[(int) $s->id] = $s;
            $parentId = (int) ($s->parent_submission_id ?: 0);
            $childrenOf[$parentId][] = $s;
        }

        // Column index per (kind, form, field), built once for the row walk
        $colIndex = [];
        foreach ($columns as $i => $col) {
            $colIndex[$col['kind'] . ':' . $col['formDefId'] . ':' . $col['fieldId'] . (isset($col['column']) ? '.' . $col['column'] : '')] = $i;
        }

        // Walk from division entries, building rows
        $rows = [];
        $rowIsTest = [];
        $divisionSubs = array_filter($submissions, fn($s) => empty($s->parent_submission_id));
        $walk = [
            'childrenOf' => $childrenOf, 'subById' => $subById, 'valueMap' => $valueMap, 'allFields' => $allFields,
            'formDefById' => $formDefById, 'colIndex' => $colIndex, 'columnCount' => count($columns),
            'selectedSet' => $selectedSet,
        ];

        foreach ($divisionSubs as $divisionSub) {
            $this->buildExportRowsHierarchical($divisionSub, [], $rows, $walk, false, $rowIsTest);
        }

        // Test entries (made in draft): a first "Test entry" column, only when the export has any
        if (in_array(true, $rowIsTest, true)) {
            array_unshift($columns, [
                'kind' => 'test', 'token' => 'test', 'formDefId' => 0, 'fieldId' => 0,
                'formTitle' => '', 'fieldLabel' => 'Test entry',
            ]);
            foreach ($rows as $i => $row) {
                array_unshift($rows[$i], $rowIsTest[$i] ? 'Yes' : '');
            }
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    // ──────────────────────────────────────────────────────────────
    // Private helpers
    // ──────────────────────────────────────────────────────────────

    /**
     * An answer as the admin reads it: a multi-column answer as its row ("School — 30 — Alternate"), others as stored.
     * With $flag, a row the question's table no longer has is marked "(not on the list)" (History shows rows as they were).
     */
    private static function shown(object $field, string $value, bool $flag = false): string
    {
        if ($field->field_type !== MultiColumn::TYPE) {
            return $value;
        }
        $table = MultiColumn::table($field->field_config ?? null);
        $text = MultiColumn::text($table, $value);

        return $flag && $text !== '' && !MultiColumn::resolve($table, $value)['known'] ? $text . ' (not on the list)' : $text;
    }

    /**
     * Get form field definitions (excluding display-only types), ordered by sort_order.
     */
    private function getFormFieldDefs(int $formDefId): array
    {
        $db = $this->getDatabase();
        $excludeTypes = array_map([$db, 'quote'], SubmissionValidator::DISPLAY_ONLY_TYPES);

        $query = $db->getQuery(true)
            ->select('ff.id, ff.label, ff.name, ff.field_type, ff.options, ff.field_config')
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->where($db->quoteName('ff.form_definition_id') . ' = ' . (int) $formDefId)
            ->where($db->quoteName('ff.field_type') . ' NOT IN (' . implode(',', $excludeTypes) . ')')
            ->order($db->quoteName('ff.sort_order') . ' ASC');

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Get child form definitions for a given parent form definition.
     */
    private function getChildFormDefs(int $parentFormDefId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('parent_form_id') . ' = ' . (int) $parentFormDefId)
            ->order($db->quoteName('sort_order') . ' ASC');

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Bulk-load field values for multiple submissions.
     *
     * @return array<int, array<int, string>>  submission_id => [field_id => value]
     */
    private function bulkLoadFieldValues(array $submissionIds): array
    {
        if (empty($submissionIds)) {
            return [];
        }

        // Answers: a Display only or Write back question has the answer above
        return (new Answers($this->getDatabase()))->of($submissionIds);
    }

    /**
     * Build a sub-form group with all entries, field values, and nested counts.
     */
    private function buildSubFormGroup(int $parentSubmissionId, object $childDef, SubmissionOverview $overview, array $clashes = []): array
    {
        $db = $this->getDatabase();

        $fields = $this->getFormFieldDefs((int) $childDef->id);

        // Load child submissions for this sub-form definition
        $query = $db->getQuery(true)
            ->select('s.id, s.uuid, s.status, s.is_test, s.created, s.modified, s.submitted_by_email, s.form_definition_id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->where($db->quoteName('s.parent_submission_id') . ' = ' . (int) $parentSubmissionId)
            ->where($db->quoteName('s.form_definition_id') . ' = ' . (int) $childDef->id)
            ->order($db->quoteName('s.modified') . ' ASC');
        $childSubs = $db->setQuery($query)->loadObjectList() ?: [];

        $childIds = array_column($childSubs, 'id');
        $valuesMap = $this->bulkLoadFieldValues($childIds);
        $historyCounts = $this->historyCounts($childIds);
        $emails = (new EmailLog($db))->summary($childIds);
        $emailState = (new EmailState($db))->ofEntries($childIds);
        $conflicts = (new ScheduleValidator($db))->conflictsOfEntries($childIds);
        $edited = $this->familyEdits(array_map('intval', $childIds));

        $entries = [];
        foreach ($childSubs as $sub) {
            $values = [];
            foreach ($fields as $field) {
                $values[$field->label] = self::shown($field, (string) ($valuesMap[(int) $sub->id][(int) $field->id] ?? ''), true);
            }
            $first = array_values(array_filter(array_map('trim', $values), fn ($v) => $v !== ''))[0] ?? '';
            $entries[] = [
                'id' => (int) $sub->id,
                'uuid' => $sub->uuid,
                'name' => $first !== '' ? $first : Text::sprintf('COM_REGFORMS_SUBMISSIONS_ENTRY_N', (int) $sub->id),
                'status' => $sub->status,
                'isTest' => (bool) $sub->is_test,
                'created' => $sub->created,
                'modified' => $sub->modified,
                'createdText' => self::dateTime($sub->created),
                'modifiedText' => self::dateTime($sub->modified),
                'values' => $values,
                'subFormCount' => $overview->subFormCount((int) $sub->id),
                // linked form id => [done, expected] (JSON object: keys are ids)
                'linked' => (object) $overview->linkedCounts((int) $sub->id),
                'historyCount' => $historyCounts[(int) $sub->id] ?? 0,
                'emailCount' => $emails[(int) $sub->id]['count'] ?? 0,
                'emailFlag' => EmailState::flag($emailState[(int) $sub->id] ?? [], self::emailTime(...)),
                'scheduleConflict' => self::conflictFlag($conflicts[(int) $sub->id] ?? []),
                'blockClash' => self::clashLines($clashes[(int) $sub->id] ?? []),
                'edited' => self::editedFlag($edited[(int) $sub->id] ?? null),
            ];
        }

        return [
            'formTitle' => $childDef->title,
            'formDefinitionId' => (int) $childDef->id,
            'linkedForms' => $overview->linkedForms((int) $childDef->id),
            'fields' => array_map(fn($f) => ['label' => $f->label, 'type' => $f->field_type], $fields),
            'entries' => $entries,
        ];
    }

    /**
     * Build linked form status for a parent submission.
     */
    private function buildLinkedFormStatus(int $parentSubmissionId, object $childDef, array $clashes = []): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('id, uuid, status, is_test, created, modified')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('parent_submission_id') . ' = ' . (int) $parentSubmissionId)
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $childDef->id)
            ->order($db->quoteName('created') . ' DESC')
            ->setLimit(1);
        $linked = $db->setQuery($query)->loadObject();
        $emails = $linked ? (new EmailLog($db))->summary([(int) $linked->id]) : [];
        $emailState = $linked ? (new EmailState($db))->ofEntries([(int) $linked->id]) : [];
        $conflicts = $linked ? (new ScheduleValidator($db))->conflictsOfEntries([(int) $linked->id]) : [];

        return [
            'formTitle' => $childDef->title,
            'formDefinitionId' => (int) $childDef->id,
            'submitted' => $linked !== null,
            'submissionId' => $linked ? (int) $linked->id : null,
            'submissionUuid' => $linked ? $linked->uuid : null,
            'status' => $linked ? $linked->status : null,
            'isTest' => $linked ? (bool) $linked->is_test : false,
            'created' => $linked ? $linked->created : null,
            'modified' => $linked ? $linked->modified : null,
            'modifiedText' => $linked ? self::dateTime($linked->modified) : '',
            'historyCount' => $linked ? ($this->historyCounts([(int) $linked->id])[(int) $linked->id] ?? 0) : 0,
            'emailCount' => $linked ? ($emails[(int) $linked->id]['count'] ?? 0) : 0,
            'emailFlag' => $linked ? EmailState::flag($emailState[(int) $linked->id] ?? [], self::emailTime(...)) : null,
            'scheduleConflict' => $linked ? self::conflictFlag($conflicts[(int) $linked->id] ?? []) : null,
            'blockClash' => $linked ? self::clashLines($clashes[(int) $linked->id] ?? []) : null,
            'edited' => $linked ? self::editedFlag($this->familyEdits([(int) $linked->id])[(int) $linked->id] ?? null) : null,
        ];
    }

    /** @var array<int, array> tournament id => ScheduleValidator::blockClashesOfTournament() */
    private array $blockClashes = [];

    /** Stored block-event clashes of a tournament (N8), once per request */
    private function blockClashesOf(int $tournamentId): array
    {
        return $this->blockClashes[$tournamentId] ??= (new ScheduleValidator($this->getDatabase()))->blockClashesOfTournament($tournamentId);
    }

    /** An entry's own clashes as sentences, or null (the chip's title and the Problems panel) */
    private static function clashLines(array $clashes): ?array
    {
        return $clashes ? array_map(fn ($c) => SubmissionProblems::clashLine($c), $clashes) : null;
    }

    /**
     * What names an entry in a team row's problems: its first answer in form order (the student's name), else null.
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    private function entryLabels(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $db = $this->getDatabase();
        $forms = $db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id'])
            ->from($db->quoteName('#__regforms_submissions'))
            ->whereIn($db->quoteName('id'), array_map('intval', $ids)))->loadAssocList('id', 'form_definition_id') ?: [];
        $values = $this->bulkLoadFieldValues(array_keys($forms));
        $fields = [];
        $out = [];
        foreach ($forms as $id => $formId) {
            foreach ($fields[$formId] ??= $this->getFormFieldDefs((int) $formId) as $field) {
                $v = trim(self::shown($field, (string) ($values[$id][(int) $field->id] ?? '')));
                if ($v !== '') {
                    $out[(int) $id] = $v;
                    break;
                }
            }
        }

        return $out;
    }

    /** A UTC time of the email log in the admin's time zone, for chip titles */
    private static function emailTime(string $utc): string
    {
        return self::dateTime($utc);
    }

    /** A stored UTC time as the Submissions screen shows every date (P40): the admin's time zone, one format */
    public static function dateTime(?string $utc): string
    {
        return $utc ? HTMLHelper::_('date', $utc, Text::_('COM_REGFORMS_DATE_TIME_FORMAT')) : '';
    }

    /**
     * An answer as the side panel lists it: several choices one per line, schedule picks as times ("09:12 AM"),
     * none as no line.
     *
     * @return string[]
     */
    public static function answerLines(string $type, string $value): array
    {
        if (trim($value) === '') {
            return [];
        }
        if ($type === 'CHECKBOX' || $type === 'SCHEDULE') {
            return array_values(array_filter(array_map(fn ($v) => ShownAnswers::text($type, trim($v)), explode('|', $value)), fn ($v) => $v !== ''));
        }

        return [$value];
    }

    /**
     * The chip of an entry's schedule conflicts (U10), or null: "accepted" when its questions allow every one
     * (confirmed by the family, or by the admin's import), else a conflict nothing allows (stored before the check,
     * or made by a later change such as a student's events). Lines for the chip's title.
     */
    private static function conflictFlag(array $conflicts): ?array
    {
        if (!$conflicts) {
            return null;
        }

        return [
            'accepted' => !array_filter($conflicts, fn ($c) => !$c['allowed']),
            'lines' => array_map(fn ($c) => Text::sprintf($c['allowed'] ? 'COM_REGFORMS_CONFLICT_ALLOWED' : 'COM_REGFORMS_CONFLICT_NOT_ALLOWED', $c['text']), $conflicts),
        ];
    }

    /**
     * Recursively build form tree nodes.
     */
    private function buildFormTreeNodes(array $byParent, int $parentId): array
    {
        $nodes = [];
        foreach (($byParent[$parentId] ?? []) as $def) {
            $nodes[] = [
                'id' => (int) $def->id,
                'title' => $def->title,
                'relationshipType' => $def->relationship_type,
                'role' => $def->role,
                'children' => $this->buildFormTreeNodes($byParent, (int) $def->id),
            ];
        }
        return $nodes;
    }

    /**
     * Build export column headers in hierarchical order.
     * Order: current form fields → linked form fields → sub-form fields (recursive).
     *
     * Each column carries its kind (field, or the metadata kinds uuid / parent_uuid / created / modified),
     * the token import matches on (`field:<form code>:<field code>`, `<kind>:<form code>`), and formTitle /
     * fieldLabel for the two header rows. An unselected form adds no columns, but its children still can.
     */
    private function buildExportColumns(
        object $formDef,
        array $childrenByParent,
        array &$columns,
        ?array $selectedSet,
        bool $includeMetadata
    ): void {
        $formDefId = (int) $formDef->id;

        if ($selectedSet === null || isset($selectedSet[$formDefId])) {
            $code = (string) $formDef->code;
            $meta = function (string $kind, string $label) use ($formDef, $formDefId, $code): array {
                return [
                    'kind' => $kind, 'token' => $kind . ':' . $code, 'formDefId' => $formDefId, 'fieldId' => 0,
                    'formTitle' => $formDef->title, 'fieldLabel' => $label,
                ];
            };

            if ($includeMetadata) {
                $columns[] = $meta('uuid', 'UUID');
                if (!empty($formDef->parent_form_id)) {
                    $columns[] = $meta('parent_uuid', 'Parent UUID');
                }
                $columns[] = $meta('created', 'Created');
                $columns[] = $meta('modified', 'Modified');
            }

            // Sequential integer keys avoid label collisions across forms with identically-named fields
            foreach ($this->getFormFieldDefs($formDefId) as $field) {
                // A multi-column question (Phase 13b): one CSV column per question column, "field:form:code.column"
                if ($field->field_type === MultiColumn::TYPE) {
                    foreach (MultiColumn::table($field->field_config ?? null)['columns'] as $c) {
                        $columns[] = [
                            'kind' => 'field',
                            'token' => 'field:' . $code . ':' . $field->name . '.' . $c['code'],
                            'formDefId' => $formDefId,
                            'fieldId' => (int) $field->id,
                            'column' => (int) $c['id'],
                            'formTitle' => $formDef->title,
                            'fieldLabel' => $field->label . ' — ' . $c['label'],
                        ];
                    }
                    continue;
                }
                $columns[] = [
                    'kind' => 'field',
                    'token' => 'field:' . $code . ':' . $field->name,
                    'formDefId' => $formDefId,
                    'fieldId' => (int) $field->id,
                    'formTitle' => $formDef->title,
                    'fieldLabel' => $field->label,
                ];
            }
        }

        // Process children: linked forms first, then sub-forms
        $children = $childrenByParent[$formDefId] ?? [];
        $linked = array_filter($children, fn($c) => $c->relationship_type === 'linked');
        $subForms = array_filter($children, fn($c) => $c->relationship_type === 'sub_form');

        foreach ($linked as $child) {
            $this->buildExportColumns($child, $childrenByParent, $columns, $selectedSet, $includeMetadata);
        }
        foreach ($subForms as $child) {
            $this->buildExportColumns($child, $childrenByParent, $columns, $selectedSet, $includeMetadata);
        }
    }

    /**
     * Put one submission's cells (metadata columns when present, then its answers) into a row.
     */
    private function putExportCells(object $submission, array &$cells, array $walk): void
    {
        $formDefId = (int) $submission->form_definition_id;
        $at = function (string $kind, int $fieldId) use ($walk, $formDefId): ?int {
            return $walk['colIndex'][$kind . ':' . $formDefId . ':' . $fieldId] ?? null;
        };

        $parent = $walk['subById'][(int) $submission->parent_submission_id] ?? null;
        foreach ([
            'uuid' => $submission->uuid,
            'parent_uuid' => $parent ? $parent->uuid : '',
            'created' => $submission->created,
            'modified' => $submission->modified,
        ] as $kind => $value) {
            if (($i = $at($kind, 0)) !== null) {
                $cells[$i] = (string) $value;
            }
        }

        $vals = $walk['valueMap'][(int) $submission->id] ?? [];
        foreach ($walk['allFields'][$formDefId] ?? [] as $field) {
            if ($field->field_type === MultiColumn::TYPE) {
                // One cell per column: the table's current row for the answer's key, else the cells it was stored with
                $table = MultiColumn::table($field->field_config ?? null);
                foreach ($table['columns'] as $c) {
                    if (($i = $walk['colIndex']['field:' . $formDefId . ':' . (int) $field->id . '.' . $c['id']] ?? null) !== null) {
                        $cells[$i] = MultiColumn::cell($table, (string) ($vals[(int) $field->id] ?? ''), $c['id']);
                    }
                }
                continue;
            }
            if (($i = $at('field', (int) $field->id)) !== null) {
                $cells[$i] = $vals[(int) $field->id] ?? '';
            }
        }
    }

    /**
     * Put an entry's cells into the row, then those of its linked entries (1:1 with their parent, so
     * they share the row; recursive, a linked form can have linked forms of its own). Collects the
     * sub-form entries of all of them (those produce the leaf rows) and the entries of unselected
     * forms (their selected descendants start rows of their own).
     */
    private function mergeExportEntry(
        object $entry,
        array &$cells,
        array $walk,
        bool &$isTest,
        array &$subFormChildren,
        array &$detached
    ): void {
        $this->putExportCells($entry, $cells, $walk);
        $isTest = $isTest || !empty($entry->is_test);
        $selectedSet = $walk['selectedSet'];

        foreach ($walk['childrenOf'][(int) $entry->id] ?? [] as $child) {
            $childFd = $walk['formDefById'][(int) $child->form_definition_id] ?? null;
            if (!$childFd) {
                continue;
            }
            if ($selectedSet !== null && !isset($selectedSet[(int) $child->form_definition_id])) {
                $detached[] = $child;
            } elseif ($childFd->relationship_type === 'linked') {
                $this->mergeExportEntry($child, $cells, $walk, $isTest, $subFormChildren, $detached);
            } elseif ($childFd->relationship_type === 'sub_form') {
                $subFormChildren[] = $child;
            }
        }
    }

    /**
     * Recursively build export rows following the hierarchical column layout.
     * Ancestor values are copied onto each row. An unselected form contributes no cells: its children
     * start rows of their own (e.g. a sub-form exported without its parent form).
     *
     * Values are keyed by column index (matching $columns array indices).
     */
    private function buildExportRowsHierarchical(
        object $submission,
        array $ancestorValues,
        array &$rows,
        array $walk,
        bool $ancestorIsTest,
        array &$rowIsTest
    ): void {
        $formDefId = (int) $submission->form_definition_id;
        if (!isset($walk['formDefById'][$formDefId])) {
            return;
        }

        // A row is a test row when any submission it is built from is a test entry
        $isTest = $ancestorIsTest || !empty($submission->is_test);
        $children = $walk['childrenOf'][(int) $submission->id] ?? [];
        $selectedSet = $walk['selectedSet'];

        if ($selectedSet !== null && !isset($selectedSet[$formDefId])) {
            foreach ($children as $child) {
                $this->buildExportRowsHierarchical($child, [], $rows, $walk, $isTest, $rowIsTest);
            }
            return;
        }

        $currentValues = $ancestorValues;
        $subFormChildren = [];
        $detached = [];
        $this->mergeExportEntry($submission, $currentValues, $walk, $isTest, $subFormChildren, $detached);

        // If there are sub-form children, recurse into them (they produce the leaf rows)
        if (!empty($subFormChildren)) {
            foreach ($subFormChildren as $subChild) {
                $this->buildExportRowsHierarchical($subChild, $currentValues, $rows, $walk, $isTest, $rowIsTest);
            }
        } else {
            // This is a leaf — emit a row indexed by column position
            $row = [];
            for ($i = 0, $n = $walk['columnCount']; $i < $n; $i++) {
                $row[$i] = $currentValues[$i] ?? '';
            }
            $rows[] = $row;
            $rowIsTest[] = $isTest;
        }

        foreach ($detached as $child) {
            $this->buildExportRowsHierarchical($child, [], $rows, $walk, $isTest, $rowIsTest);
        }
    }

    protected function populateState($ordering = 'a.created', $direction = 'DESC'): void
    {
        parent::populateState($ordering, $direction);
    }
}
