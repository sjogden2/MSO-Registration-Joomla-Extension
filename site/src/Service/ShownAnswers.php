<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * What a family sees of an entry: its shown questions and their answers. The one source for the public summary
 * page, the email placeholders and linked-form auto-fill (tech_docs/FRONTEND.md, "Shown answers").
 *
 * A question a show rule hides is left out, decided from the stored answers when read, so a rule added after the
 * answers were stored hides them too.
 */
final class ShownAnswers
{
    private SubmissionValidator $validator;
    /** @var array<int, object|null> submission id => id, tournament_id, form_definition_id, parent_submission_id */
    private array $submissions = [];
    /** @var array<int, array<int, string>> submission id => field id => stored answer of a shown question */
    private array $ownShown = [];
    /** @var array<int, array<int, true>> submission id => field id => true for the questions its rules hide */
    private array $hidden = [];
    /** @var array<int, array> submission id => entry() */
    private array $entries = [];

    public function __construct(private DatabaseInterface $db, ?SubmissionValidator $validator = null)
    {
        $this->validator = $validator ?? new SubmissionValidator($db);
    }

    /**
     * The shown questions of an entry, in form order (display-only types left out), answered or not:
     * [['fieldId', 'code', 'label', 'type', 'sort', 'inResults', 'value' (stored, '' = none), 'text' (as shown)], ...]
     */
    public function entry(int $submissionId): array
    {
        if (isset($this->entries[$submissionId])) {
            return $this->entries[$submissionId];
        }
        $sub = $this->submission($submissionId);
        if (!$sub) {
            return [];
        }
        $shown = $this->ownShown($submissionId);
        $hidden = $this->hiddenIds($submissionId);
        $out = [];
        foreach ($this->validator->getFields((int) $sub->form_definition_id) as $id => $field) {
            if (in_array($field->field_type, SubmissionValidator::DISPLAY_ONLY_TYPES, true) || isset($hidden[$id])) {
                continue;
            }
            $value = (string) ($shown[$id] ?? '');
            $out[] = ['fieldId' => (int) $id, 'code' => (string) $field->name, 'label' => (string) $field->label,
                'type' => (string) $field->field_type, 'sort' => (int) $field->sort_order, 'inResults' => (bool) (int) $field->show_in_results,
                'value' => $value, 'text' => self::text((string) $field->field_type, $value)];
        }

        return $this->entries[$submissionId] = $out;
    }

    /**
     * Placeholder values of an entry ([[code]] and [[form-code:code]]): every question of its form, as shown;
     * '' where hidden or unanswered (never the placeholder text). With $chain, the entries above follow, the
     * nearest entry winning a shared code.
     *
     * @return array<string, string>
     */
    public function placeholders(int $submissionId, bool $chain = true): array
    {
        $map = [];
        for ($id = $submissionId, $seen = []; $id && !isset($seen[$id]); $id = $chain ? (int) ($this->submission($id)->parent_submission_id ?? 0) : 0) {
            $seen[$id] = true;
            $sub = $this->submission($id);
            if (!$sub) {
                break;
            }
            $formCode = (string) ($this->validator->getFormDefinition((int) $sub->tournament_id, (int) $sub->form_definition_id)->code ?? '');
            $text = array_column($this->entry($id), 'text', 'fieldId');
            foreach ($this->validator->getFields((int) $sub->form_definition_id) as $fid => $field) {
                if (in_array($field->field_type, SubmissionValidator::DISPLAY_ONLY_TYPES, true)) {
                    continue;
                }
                $map[(string) $field->name] ??= $text[$fid] ?? '';
                if ($formCode !== '') {
                    $map[$formCode . ':' . $field->name] ??= $text[$fid] ?? '';
                }
            }
        }

        return $map;
    }

    /**
     * The answers of an entry and the entries above it by field id, as shown ('' where hidden or unanswered): what an
     * "Answer from an earlier form" question (#78) displays.
     *
     * @return array<int, string>
     */
    public function chainTexts(int $submissionId): array
    {
        $out = [];
        for ($id = $submissionId, $seen = []; $id && !isset($seen[$id]) && $this->submission($id); $id = (int) $this->submission($id)->parent_submission_id) {
            $seen[$id] = true;
            $out += array_column($this->entry($id), 'text', 'fieldId');
        }

        return $out;
    }

    /**
     * Stored answers of an entry and the entries above it by field code, nearest entry first, hidden questions left
     * out (linked-form auto-fill).
     *
     * @return array<string, string>
     */
    public function chainByCode(int $submissionId): array
    {
        $out = [];
        for ($id = $submissionId, $seen = []; $id && !isset($seen[$id]); $id = (int) ($this->submission($id)->parent_submission_id ?? 0)) {
            $seen[$id] = true;
            $sub = $this->submission($id);
            if (!$sub) {
                break;
            }
            $fields = $this->validator->getFields((int) $sub->form_definition_id);
            foreach ($this->ownShown($id) as $fid => $value) {
                if (isset($fields[$fid])) {
                    $out[(string) $fields[$fid]->name] ??= $value;
                }
            }
        }

        return $out;
    }

    /**
     * A table of entries of one form: a column for every question shown in at least one entry, in form order;
     * '' where an entry does not show it. $resultsOnly: only questions marked "Show in results".
     *
     * @param array[] $entries entry() of each entry
     * @return array{columns: array<int, string>, rows: array<int, array<int, string>>} columns: field id => label
     */
    public static function table(array $entries, bool $resultsOnly = false): array
    {
        $labels = [];
        $sort = [];
        foreach ($entries as $entry) {
            foreach ($entry as $q) {
                if (($resultsOnly && !$q['inResults']) || isset($labels[$q['fieldId']])) {
                    continue;
                }
                $labels[$q['fieldId']] = $q['label'];
                $sort[$q['fieldId']] = $q['sort'];
            }
        }
        $ids = array_keys($labels);
        usort($ids, fn ($a, $b) => [$sort[$a], $a] <=> [$sort[$b], $b]);
        $columns = [];
        foreach ($ids as $id) {
            $columns[$id] = $labels[$id];
        }
        $rows = [];
        foreach ($entries as $entry) {
            $text = array_column($entry, 'text', 'fieldId');
            $row = [];
            foreach ($columns as $id => $_) {
                $row[$id] = $text[$id] ?? '';
            }
            $rows[] = $row;
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /** An answer as shown: a picked timeslot reads as its time ("09:00:selected" -> "09:00 AM"); others as stored. */
    public static function text(string $type, string $value): string
    {
        if ($type !== 'SCHEDULE') {
            return $value;
        }
        $value = str_replace(':selected', '', $value);
        if (preg_match('/^(\d{2}):(\d{2})$/', $value, $m)) {
            $h = (int) $m[1];
            return sprintf('%02d:%s %s', $h % 12 ?: 12, $m[2], $h < 12 ? 'AM' : 'PM');
        }

        return $value;
    }

    /** field id => true for the questions of an entry its show rules hide (from the stored answers, top down) */
    private function hiddenIds(int $submissionId): array
    {
        $this->ownShown($submissionId);

        return $this->hidden[$submissionId] ?? [];
    }

    /** field id => stored answer of the entry's shown questions; fills $this->hidden */
    private function ownShown(int $submissionId, array $seen = []): array
    {
        if (isset($this->ownShown[$submissionId])) {
            return $this->ownShown[$submissionId];
        }
        $sub = $this->submission($submissionId);
        if (!$sub || isset($seen[$submissionId])) {
            return [];
        }
        $seen[$submissionId] = true;
        // The answers above, as shown (a hidden question counts as unanswered for the rules below it)
        $above = [];
        for ($id = (int) $sub->parent_submission_id; $id && !isset($seen[$id]); $id = (int) ($this->submission($id)->parent_submission_id ?? 0)) {
            $above += $this->ownShown($id, $seen);
            $seen[$id] = true;
        }
        $formDef = $this->validator->getFormDefinition((int) $sub->tournament_id, (int) $sub->form_definition_id);
        $own = $this->stored($submissionId);
        $hidden = array_filter(ShowRules::visibility($this->validator->formRules($formDef), $own + $above), fn ($s) => !$s);
        $this->hidden[$submissionId] = array_fill_keys(array_keys($hidden), true);

        return $this->ownShown[$submissionId] = array_diff_key($own, $hidden);
    }

    /** @return array<int, string> field id => stored answer */
    private function stored(int $submissionId): array
    {
        $db = $this->db;
        $rows = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['field_id', 'value']))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('submission_id') . ' = ' . $submissionId))->loadAssocList('field_id', 'value') ?: [];
        $out = [];
        foreach ($rows as $fid => $value) {
            $out[(int) $fid] = (string) $value;
        }

        return $out;
    }

    private function submission(int $submissionId): ?object
    {
        if (!array_key_exists($submissionId, $this->submissions)) {
            $db = $this->db;
            $this->submissions[$submissionId] = $db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'tournament_id', 'form_definition_id', 'parent_submission_id']))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . $submissionId))->loadObject() ?: null;
        }

        return $this->submissions[$submissionId];
    }
}
