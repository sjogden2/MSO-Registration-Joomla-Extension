<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * The one read path for entries' answers. A Display only or Write back question (#78, #80) has no answer of its own:
 * its answer is the stored answer of the question it fills from, in the entry above whose form holds that question.
 * Every reader of an entry's answers uses this class (gate: tests/Unit/AnswersReadGateTest.php).
 * Design: tech_docs/design/parent-fields.md.
 */
final class Answers
{
    /** @var array<int, object|null> submission id => id, form_definition_id, parent_submission_id */
    private array $entries = [];
    /** @var array<int, array<int, array{source: int, form: int, mode: string}>> form id => one-copy question => its source */
    private array $oneCopy = [];
    /** @var array<int, array<int, string>> answers loaded by prime(), read by of() */
    private array $primed = [];

    public function __construct(private DatabaseInterface $db)
    {
    }

    /**
     * Answers of the given entries: submission id => field id => answer. A one-copy question has the answer of its
     * source in the entry above (no entry when that has none); an answer stored for it earlier (as a Starting value)
     * is not used.
     *
     * @param int[] $submissionIds
     * @return array<int, array<int, string>>
     */
    public function of(array $submissionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $submissionIds))));
        if (!$ids) {
            return [];
        }
        if ($this->primed) {
            $hit = [];
            foreach ($ids as $id) {
                if (!array_key_exists($id, $this->primed)) {
                    $hit = null;
                    break;
                }
                $hit[$id] = $this->primed[$id];
            }
            if ($hit !== null) {
                return $hit;
            }
        }
        $out = array_fill_keys($ids, []);
        foreach ($this->stored($ids) as $row) {
            $out[(int) $row->submission_id][(int) $row->field_id] = (string) $row->value;
        }

        // One-copy questions: [entry above => [source => [[entry, question], ...]]]
        $this->load($ids);
        $wanted = [];
        foreach ($ids as $id) {
            foreach ($this->oneCopyOf($id) as $fieldId => $copy) {
                unset($out[$id][$fieldId]);
                $target = $this->entryAbove($id, $copy['form']);
                if ($target) {
                    $wanted[$target][$copy['source']][] = [$id, $fieldId];
                }
            }
        }
        if ($wanted) {
            foreach ($this->stored(array_keys($wanted)) as $row) {
                foreach ($wanted[(int) $row->submission_id][(int) $row->field_id] ?? [] as [$id, $fieldId]) {
                    $out[$id][$fieldId] = (string) $row->value;
                }
            }
        }

        return $out;
    }

    /**
     * Read-only lists of many entries (the reminders page): load their answers at once; of() and forEntry() then
     * answer from memory. Never on an instance that reads after a write.
     *
     * @param int[] $submissionIds
     */
    public function prime(array $submissionIds): void
    {
        $this->primed = $this->of($submissionIds) + $this->primed;
    }

    /** Answers of one entry: field id => answer (see of()). */
    public function forEntry(int $submissionId): array
    {
        return $this->of([$submissionId])[$submissionId] ?? [];
    }

    /**
     * The one-copy questions of an entry's form: field id => [source field id, source form id, mode].
     *
     * @return array<int, array{source: int, form: int, mode: string}>
     */
    public function oneCopyOf(int $submissionId): array
    {
        $entry = $this->entry($submissionId);

        return $entry ? $this->oneCopyOfForm((int) $entry->form_definition_id) : [];
    }

    /** @return array<int, array{source: int, form: int, mode: string}> */
    public function oneCopyOfForm(int $formId): array
    {
        if (!isset($this->oneCopy[$formId])) {
            $db = $this->db;
            $copies = [];
            foreach ($db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'field_config']))
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . $formId)
                ->where($db->quoteName('field_config') . ' LIKE ' . $db->quote('%fillFrom%')))->loadObjectList() ?: [] as $f) {
                $fill = FillFrom::of($f->field_config);
                if (FillFrom::isOneCopy($fill) && $fill['fieldId']) {
                    $copies[(int) $f->id] = ['source' => $fill['fieldId'], 'form' => 0, 'mode' => $fill['mode']];
                }
            }
            if ($copies) {
                $forms = $db->setQuery($db->getQuery(true)
                    ->select($db->quoteName(['id', 'form_definition_id']))
                    ->from($db->quoteName('#__regforms_form_fields'))
                    ->whereIn($db->quoteName('id'), array_column($copies, 'source')))->loadAssocList('id', 'form_definition_id') ?: [];
                foreach ($copies as $id => $copy) {
                    $copies[$id]['form'] = (int) ($forms[$copy['source']] ?? 0);
                }
            }
            $this->oneCopy[$formId] = $copies;
        }

        return $this->oneCopy[$formId];
    }

    /** The entry above $submissionId (or itself) whose form is $formId; 0 when there is none. */
    public function entryAbove(int $submissionId, int $formId): int
    {
        for ($id = $submissionId, $seen = []; $id && !isset($seen[$id]); $id = (int) ($this->entry($id)->parent_submission_id ?? 0)) {
            $seen[$id] = true;
            $entry = $this->entry($id);
            if (!$entry) {
                return 0;
            }
            if ((int) $entry->form_definition_id === $formId) {
                return $id;
            }
        }

        return 0;
    }

    /** @return object[] rows of submission_id, field_id, value */
    private function stored(array $submissionIds): array
    {
        $db = $this->db;

        return $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['submission_id', 'field_id', 'value']))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->whereIn($db->quoteName('submission_id'), array_map('intval', $submissionIds)))->loadObjectList() ?: [];
    }

    /** Load the entries and, level by level, the entries above them (one query per level). */
    private function load(array $ids): void
    {
        for ($missing = $ids, $guard = 0; $missing && $guard < 50; $guard++) {
            $missing = array_values(array_filter($missing, fn ($id) => !array_key_exists($id, $this->entries)));
            if (!$missing) {
                return;
            }
            $db = $this->db;
            $rows = $db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'form_definition_id', 'parent_submission_id']))
                ->from($db->quoteName('#__regforms_submissions'))
                ->whereIn($db->quoteName('id'), $missing))->loadObjectList('id') ?: [];
            foreach ($missing as $id) {
                $this->entries[$id] = $rows[$id] ?? null;
            }
            $missing = array_values(array_filter(array_map(fn ($r) => (int) $r->parent_submission_id, $rows)));
        }
    }

    private function entry(int $submissionId): ?object
    {
        if (!array_key_exists($submissionId, $this->entries)) {
            $this->load([$submissionId]);
        }

        return $this->entries[$submissionId] ?? null;
    }
}
