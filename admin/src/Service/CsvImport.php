<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\Answers;
use Joomla\Component\Regforms\Site\Service\FillFrom;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\OptionLimits;
use Joomla\Component\Regforms\Site\Service\RuleCleanup;
use Joomla\Component\Regforms\Site\Service\ScheduleValidator;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Component\Regforms\Site\Service\TournamentMutex;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;
use Joomla\Component\Regforms\Site\Service\ValueWriter;
use Joomla\Database\DatabaseInterface;

/**
 * The CSV import's writes (Phase 6; design tech_docs/ADMIN.md "CSV import"). Preview and Import run the same pass:
 * under the tournament lock, in one transaction, every entry goes through the checks of a public submit or edit,
 * in order (parents first), so later entries see the earlier ones (option limits, schedule capacity, rules). The
 * preview rolls back; the import commits only when nothing refuses, the admin accepted the answer problems, and
 * the planned writes are the ones the preview showed (fingerprint).
 *
 * Never bypassed: UUIDs, tournament and form ownership, parent links, linked-form and sub-form counts, option
 * limits, schedule checks. Bypassable (listed; "Import anyway"): Required questions left empty, answers that fail
 * their question's check, unreadable Created/Modified times. No emails are sent.
 */
final class CsvImport
{
    public const DATETIME = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

    private SubmissionValidator $validator;
    private RuleCleanup $rules;

    public function __construct(private DatabaseInterface $db, private int $tournamentId)
    {
        $this->validator = new SubmissionValidator($db);
        $this->rules = new RuleCleanup($db, $this->validator);
    }

    /** Forms in export order with their questions (no layout types): the CsvImportMapping catalog. */
    public function catalog(): array
    {
        $db = $this->db;
        $forms = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'code', 'title', 'parent_form_id', 'relationship_type', 'sort_order']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $this->tournamentId)
            ->order($db->quoteName('sort_order')))->loadObjectList() ?: [];
        $children = [];
        foreach ($forms as $f) {
            $children[(int) $f->parent_form_id][] = $f;
        }
        $out = [];
        $walk = function (int $parent) use (&$walk, &$out, $children) {
            $kids = $children[$parent] ?? [];
            // Same order as the export: the form, its linked forms, then its sub-forms
            foreach (['division', 'linked', 'sub_form'] as $rel) {
                foreach ($kids as $f) {
                    if ($f->relationship_type !== $rel) {
                        continue;
                    }
                    $fields = [];
                    foreach ($this->validator->getFields((int) $f->id) as $field) {
                        if (in_array($field->field_type, SubmissionValidator::DISPLAY_ONLY_TYPES, true)) {
                            continue;
                        }
                        $fields[] = [
                            'id' => (int) $field->id, 'code' => (string) $field->name, 'label' => (string) $field->label,
                            'type' => (string) $field->field_type, 'copy' => $this->validator->oneCopyMode($field),
                            'required' => (bool) $field->required,
                        ] + ($field->field_type === MultiColumn::TYPE ? ['columns' => array_map(fn ($c) => ['id' => $c['id'], 'code' => $c['code'],
                            'label' => $c['label'], 'key' => $c['id'] === MultiColumn::table($field->config)['key']], MultiColumn::table($field->config)['columns'])] : []);
                    }
                    $out[] = ['id' => (int) $f->id, 'code' => (string) $f->code, 'title' => (string) $f->title,
                        'parent' => (int) $f->parent_form_id, 'relationship' => (string) $f->relationship_type, 'fields' => $fields];
                    $walk((int) $f->id);
                }
            }
        };
        $walk(0);

        return $out;
    }

    /**
     * One pass over the entries; committed only when $commit and allowed (see the class comment).
     *
     * @param array       $entries     CsvImportEntries::build()['entries']
     * @param bool        $copies      Insert as new copies: every entry of the file gets a new UUID
     * @param string|null $fingerprint the preview's fingerprint (required to commit)
     * @return array{committed: bool, counts: array, problems: list<array{row: int, form: string, message: string, bypassable: bool}>,
     *               dropped: list<array>, changes: list<array>, removedByRules: int, fingerprint: string}
     */
    public function run(array $entries, bool $copies, bool $commit, bool $bypass, ?string $fingerprint, int $userId): array
    {
        return TournamentMutex::run($this->db, $this->tournamentId, function () use ($entries, $copies, $commit, $bypass, $fingerprint, $userId) {
            TournamentLock::assertEditable($this->db, $this->tournamentId);
            $this->db->transactionStart();
            try {
                $result = $this->pass($entries, $copies, $userId);
                $blocked = array_filter($result['problems'], fn ($p) => !$p['bypassable']);
                $result['committed'] = $commit && !$blocked && ($bypass || !$result['problems'])
                    && $fingerprint !== null && hash_equals($result['fingerprint'], $fingerprint);
                $result['committed'] ? $this->db->transactionCommit() : $this->db->transactionRollback();
            } catch (\Throwable $e) {
                $this->db->transactionRollback();
                throw $e;
            }

            return $result;
        });
    }

    private function pass(array $entries, bool $copies, int $userId): array
    {
        $db = $this->db;
        $tournament = $db->setQuery($db->getQuery(true)->select($db->quoteName('status'))->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . $this->tournamentId))->loadResult();
        $forms = [];
        foreach ($this->catalog() as $form) {
            $forms[$form['id']] = $form;
        }
        $labels = [];
        foreach ($forms as $form) {
            foreach ($form['fields'] as $field) {
                $labels[$field['id']] = $field['label'];
            }
        }

        $answers = new Answers($db);
        $writer = new ValueWriter($db);
        $limits = new OptionLimits($db);
        $schedule = new ScheduleValidator($db);
        $now = Factory::getDate()->toSql();
        $newUuid = [];          // file UUID => new UUID (Insert as new copies)
        $done = [];             // file UUID => submission id (written or unchanged in this pass)
        $doneForm = [];         // file UUID => form id of that entry
        $failed = [];           // file UUID => true (an entry that refused)
        $linkedTaken = [];      // "parent id:form id" => true (linked entries created in this pass)
        $subFormCount = [];     // "parent id:form id" => sub-form entries created in this pass
        $counts = [];
        $problems = [];
        $dropped = [];
        $changes = [];
        $plan = [];
        $this->rules->removed = 0;

        foreach ($entries as $e) {
            $form = $forms[$e['form']];
            $formDef = $this->validator->getFormDefinition($this->tournamentId, $form['id']);
            $where = ['row' => $e['row'], 'form' => $form['title'], 'uuid' => $e['uuid']];
            $refuse = function (string $message) use (&$problems, &$failed, $where, $e) {
                $problems[] = $where + ['message' => $message, 'bypassable' => false];
                $failed[$e['uuid']] = true;
            };
            $uuid = $copies ? ($newUuid[$e['uuid']] ??= SubmissionValidator::newUuid()) : $e['uuid'];
            $existing = $copies ? null : $db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'tournament_id', 'form_definition_id', 'parent_submission_id']))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('uuid') . ' = ' . $db->quote($uuid)))->loadObject();

            if ($existing && (int) $existing->tournament_id !== $this->tournamentId) {
                $refuse('This UUID belongs to an entry of another tournament. Tick "Insert as new copies" to add it as a new entry.');
                continue;
            }
            if ($existing && (int) $existing->form_definition_id !== $form['id']) {
                $refuse('This UUID belongs to an entry of another form of this tournament.');
                continue;
            }

            // Parent: an entry of this file (written in this pass) or stored in this tournament, of the parent form
            $parentId = null;
            if ($form['parent']) {
                if (isset($failed[$e['parent']])) {
                    $refuse('Not imported because its parent entry (' . $e['parent'] . ') has a problem.');
                    continue;
                }
                $parentId = $done[$e['parent']] ?? null;
                if ($parentId !== null && $doneForm[$e['parent']] !== $form['parent']) {
                    $refuse('Its parent entry ' . $e['parent'] . ' is not a "' . $forms[$form['parent']]['title'] . '" entry of this tournament.');
                    continue;
                }
                if ($parentId === null) {
                    $parent = $db->setQuery($db->getQuery(true)
                        ->select($db->quoteName(['id', 'form_definition_id', 'tournament_id']))
                        ->from($db->quoteName('#__regforms_submissions'))
                        ->where($db->quoteName('uuid') . ' = ' . $db->quote($e['parent'])))->loadObject();
                    if (!$parent || (int) $parent->tournament_id !== $this->tournamentId || (int) $parent->form_definition_id !== $form['parent']) {
                        $refuse('Its parent entry ' . $e['parent'] . ' is not a "' . $forms[$form['parent']]['title'] . '" entry of this tournament.');
                        continue;
                    }
                    $parentId = (int) $parent->id;
                }
                if ($existing && (int) $existing->parent_submission_id !== $parentId) {
                    $refuse('The file puts this entry under another parent entry; the import does not move entries.');
                    continue;
                }
                $key = $parentId . ':' . $form['id'];
                if (!$existing && $form['relationship'] === 'linked') {
                    if (isset($linkedTaken[$key]) || $this->childCount($parentId, $form['id'])) {
                        $refuse('Its parent entry already has a "' . $form['title'] . '" entry.');
                        continue;
                    }
                    $linkedTaken[$key] = true;
                }
                if (!$existing && $form['relationship'] === 'sub_form') {
                    $max = (int) $formDef->max_instances;
                    if ($this->childCount($parentId, $form['id']) + 1 > $max) {
                        $refuse('Its parent entry would have more than ' . $max . ' "' . $form['title'] . '" entries (the form\'s Max entries). To import them, raise it first.');
                        continue;
                    }
                }
            }

            // Answers: the stored ones (an update keeps what the file does not cover), then the file's
            $own = array_flip(array_column(array_filter($form['fields'], fn ($f) => $f['copy'] === null), 'id'));
            $stored = $existing ? array_intersect_key($answers->forEntry((int) $existing->id), $own) : [];
            $merged = $e['values'] + $stored;
            $parentAnswers = $parentId ? $this->rules->chainAnswers($parentId) : [];
            // A Write back question is checked with the earlier answer it shows (Required, rules); it is never written here
            foreach ($form['fields'] as $f) {
                if ($f['copy'] === 'writeback') {
                    $source = (int) (FillFrom::of($this->validator->getFields($form['id'])[$f['id']]->config)['fieldId'] ?? 0);
                    $merged[$f['id']] = (string) ($parentAnswers[$source] ?? '');
                }
            }
            $payload = [];
            foreach ($merged as $fieldId => $value) {
                $payload[] = ['fieldId' => $fieldId, 'answer' => $value];
            }
            $soft = [];
            try {
                $values = $this->validator->splitWriteBack($formDef, $this->validator->normaliseAnswers($formDef, $payload, $parentAnswers, $hidden, $soft))[0];
                $fieldDefs = $this->validator->getFields($form['id']);
                $limits->check($values, $fieldDefs, $existing ? (int) $existing->id : null, $stored);
                // An admin's import: conflicts a question allows count as confirmed; others are refused like on the site
                $schedule->validateScheduleSelection($values, $formDef, $fieldDefs, $existing ? (int) $existing->id : null, $stored, $parentId ?: null, null, null);
                // Block-event clashes (N8): refused like on the site, when the events answer is new or changed
                $schedule->checkBlockClashes($values, $formDef, $stored, $parentAnswers);
            } catch (ValidationException $ex) {
                $refuse($ex->getMessage());
                continue;
            }
            // Answer problems count only where this import writes (an unchanged entry keeps what it has)
            $listSoft = function () use (&$problems, $soft, $where) {
                foreach ($soft as $message) {
                    $problems[] = $where + ['message' => $message, 'bypassable' => true];
                }
            };
            foreach ($hidden as $fieldId) {
                if (trim($e['values'][$fieldId] ?? '') !== '') {
                    $dropped[] = $where + ['question' => $labels[$fieldId], 'value' => $e['values'][$fieldId]];
                }
            }

            $time = function (string $kind, ?string $default) use ($e, &$problems, $where): ?string {
                $v = $e[$kind] ?? null;
                if ($v === null || $v === '') {
                    return $default;
                }
                if (!preg_match(self::DATETIME, $v) || !\DateTime::createFromFormat('!Y-m-d H:i:s', $v)) {
                    $problems[] = $where + ['message' => ucfirst($kind) . ' "' . $v . '" is not a date and time (YYYY-MM-DD HH:MM:SS); the import uses the current time.', 'bypassable' => true];

                    return $default;
                }

                return $v;
            };

            if (!$existing) {
                $created = $time('created', $now);
                $modified = $time('modified', $created);
                $row = (object) [
                    'uuid' => $uuid,
                    'tournament_id' => $this->tournamentId,
                    'form_definition_id' => $form['id'],
                    'parent_submission_id' => $parentId,
                    'status' => 'submitted',
                    'submitted_by_email' => $this->validator->findSubmitterEmail($form['id'], $values),
                    // As on the public site: entries made in a Draft tournament are tests, and anything under a test entry
                    'is_test' => (TournamentStatus::createsTestEntries((string) $tournament) || ($parentId && $this->isTest($parentId))) ? 1 : 0,
                    'created' => $created,
                    'modified' => $modified,
                ];
                $listSoft();
                $db->insertObject('#__regforms_submissions', $row);
                $id = (int) $db->insertid();
                $writer->insertNew($id, $values);
                $done[$e['uuid']] = $id;
                $doneForm[$e['uuid']] = $form['id'];
                $counts[$form['id']]['create'] = ($counts[$form['id']]['create'] ?? 0) + 1;
                ksort($values);
                $plan[] = ['create', $e['form'], $e['uuid'], $e['parent'], $e['created'] ?? null, $e['modified'] ?? null, $values];
                continue;
            }

            $id = (int) $existing->id;
            $done[$e['uuid']] = $id;
                $doneForm[$e['uuid']] = $form['id'];
            $changed = [];
            foreach ($values as $fieldId => $value) {
                $old = (string) ($stored[$fieldId] ?? '');
                if ($old !== (string) $value) {
                    $changed[$fieldId] = [$old, (string) $value];
                }
            }
            $clears = array_values(array_filter($hidden, fn ($f) => trim((string) ($stored[$f] ?? '')) !== ''));
            if (!$changed && !$clears) {
                $counts[$form['id']]['unchanged'] = ($counts[$form['id']]['unchanged'] ?? 0) + 1;
                continue;
            }
            $listSoft();
            foreach ($changed as $fieldId => [$old, $new]) {
                $changes[] = $where + ['question' => $labels[$fieldId], 'old' => $old, 'new' => $new];
            }
            $writer->change($id, $values, ValueWriter::IMPORT, $userId);
            $this->rules->removed += count($writer->clear($id, $hidden, ValueWriter::RULE, $userId));
            $this->rules->below($id, $answers->forEntry($id) + $parentAnswers, $this->tournamentId);
            $q = $db->getQuery(true)
                ->update($db->quoteName('#__regforms_submissions'))
                ->set($db->quoteName('status') . ' = ' . $db->quote('edited'))
                ->set($db->quoteName('modified') . ' = ' . $db->quote($now))
                ->where($db->quoteName('id') . ' = ' . $id);
            $email = $this->validator->findSubmitterEmail($form['id'], $values);
            if ($email !== null) {
                $q->set($db->quoteName('submitted_by_email') . ' = ' . $db->quote($email));
            }
            $db->setQuery($q)->execute();
            $counts[$form['id']]['update'] = ($counts[$form['id']]['update'] ?? 0) + 1;
            ksort($changed);
            sort($clears);
            $plan[] = ['update', $e['form'], $e['uuid'], $changed, $clears];
        }

        return [
            'counts' => $counts,
            'problems' => $problems,
            'dropped' => $dropped,
            'changes' => $changes,
            'removedByRules' => $this->rules->removed,
            'fingerprint' => hash('sha256', json_encode([$copies, $plan, $problems], JSON_THROW_ON_ERROR)),
        ];
    }

    /** Entries of a form stored under a parent entry (inside this pass's transaction: includes this pass's). */
    private function childCount(int $parentId, int $formId): int
    {
        $db = $this->db;

        return (int) $db->setQuery($db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('parent_submission_id') . ' = ' . $parentId)
            ->where($db->quoteName('form_definition_id') . ' = ' . $formId))->loadResult();
    }

    private function isTest(int $submissionId): bool
    {
        $db = $this->db;

        return (bool) $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('is_test'))
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('id') . ' = ' . $submissionId))->loadResult();
    }
}
