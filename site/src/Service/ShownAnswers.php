<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * What a family sees of an entry: its shown questions and their answers. The one source for the public summary
 * page, the email placeholders and Fill from (tech_docs/FRONTEND.md, "Shown answers"). Answers are read through
 * Answers, so a Display only or Write back question shows the answer above.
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

    private Answers $answers;

    public function __construct(private DatabaseInterface $db, ?SubmissionValidator $validator = null)
    {
        $this->validator = $validator ?? new SubmissionValidator($db);
        $this->answers = new Answers($db);
    }

    /**
     * The shown questions of an entry, in form order (display-only types left out), answered or not:
     * [['fieldId', 'code', 'label', 'type', 'sort', 'value' (stored, '' = none), 'text' (as shown)], ...]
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
                'type' => (string) $field->field_type, 'sort' => (int) $field->sort_order,
                'value' => $value, 'text' => self::text((string) $field->field_type, $value, $field->config)];
        }

        return $this->entries[$submissionId] = $out;
    }

    /**
     * What an edit changed, as the family sees it ([[#changes]], N34): one line per changed answer of a question the
     * entry shows after the edit, in form order, "Label: old → new" (as shown; "—" for no answer).
     *
     * @param array<int, array{0: ?string, 1: ?string}> $changed ValueWriter::change() of the edit
     * @return string[]
     */
    public function changes(int $submissionId, array $changed): array
    {
        $out = [];
        foreach ($this->entry($submissionId) as $q) {
            if (!isset($changed[$q['fieldId']])) {
                continue;
            }
            [$old, $new] = $changed[$q['fieldId']];
            $config = $q['type'] === MultiColumn::TYPE ? ($this->validator->fieldById($q['fieldId'])->config ?? null) : null;
            $text = fn (?string $v) => ($v ?? '') !== '' ? self::text($q['type'], (string) $v, $config) : "\u{2014}";
            $out[] = $q['label'] . ': ' . $text($old) . " \u{2192} " . $text($new);
        }

        return $out;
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
            $value = array_column($this->entry($id), 'value', 'fieldId');
            foreach ($this->validator->getFields((int) $sub->form_definition_id) as $fid => $field) {
                if (in_array($field->field_type, SubmissionValidator::DISPLAY_ONLY_TYPES, true)) {
                    continue;
                }
                $map[(string) $field->name] ??= $text[$fid] ?? '';
                if ($formCode !== '') {
                    $map[$formCode . ':' . $field->name] ??= $text[$fid] ?? '';
                }
                // A multi-column question (Phase 13b): [[code.column-code]] is one cell of the row
                if ($field->field_type === MultiColumn::TYPE) {
                    $table = MultiColumn::table($field->config);
                    foreach ($table['columns'] as $c) {
                        $cell = isset($value[$fid]) ? MultiColumn::cell($table, (string) $value[$fid], $c['id']) : '';
                        $map[$field->name . '.' . $c['code']] ??= $cell;
                        if ($formCode !== '') {
                            $map[$formCode . ':' . $field->name . '.' . $c['code']] ??= $cell;
                        }
                    }
                }
            }
        }

        return $map;
    }

    /**
     * The stored answers of an entry and the entries above it by field id, hidden questions left out: what
     * Fill from (#79) starts a question with.
     *
     * @return array<int, string>
     */
    public function chainValues(int $submissionId): array
    {
        $out = [];
        for ($id = $submissionId, $seen = []; $id && !isset($seen[$id]) && $this->submission($id); $id = (int) $this->submission($id)->parent_submission_id) {
            $seen[$id] = true;
            $out += $this->ownShown($id);
        }

        return $out;
    }

    /**
     * The questions of an entry and the entries above it that a rule hides (field id => true): a Display only or Write
     * back question showing one of them is hidden too.
     *
     * @return array<int, true>
     */
    public function chainHidden(int $submissionId): array
    {
        $out = [];
        for ($id = $submissionId, $seen = []; $id && !isset($seen[$id]) && $this->submission($id); $id = (int) $this->submission($id)->parent_submission_id) {
            $seen[$id] = true;
            $out += $this->hiddenIds($id);
        }

        return $out;
    }

    /**
     * A table of entries of one form: a column for every question shown in at least one entry, in form order;
     * '' where an entry does not show it.
     *
     * @param array[] $entries entry() of each entry
     * @return array{columns: array<int, string>, rows: array<int, array<int, string>>} columns: field id => label
     */
    public static function table(array $entries): array
    {
        $labels = [];
        $sort = [];
        foreach ($entries as $entry) {
            foreach ($entry as $q) {
                if (isset($labels[$q['fieldId']])) {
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

    /**
     * An answer as shown: a picked timeslot reads as its time ("09:00:selected" -> "09:00 AM"), a multi-column answer
     * as its row ("School — 30 — Alternate", from the question's $config); others as stored.
     */
    public static function text(string $type, string $value, array|string|null $config = null): string
    {
        if ($type === MultiColumn::TYPE) {
            return MultiColumn::text(MultiColumn::table($config), $value);
        }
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
        $own = $this->answers->forEntry($submissionId);
        $hidden = array_filter(ShowRules::visibility($this->validator->formRules($formDef), $own + $above), fn ($s) => !$s);
        // A Display only or Write back question is hidden where the answer it shows is (#78, #80)
        foreach ($this->answers->oneCopyOf($submissionId) as $fieldId => $copy) {
            $target = $this->answers->entryAbove($submissionId, $copy['form']);
            if (!$target || isset($this->hidden[$target][$copy['source']])) {
                $hidden[$fieldId] = false;
            }
        }
        $this->hidden[$submissionId] = array_fill_keys(array_keys($hidden), true);

        return $this->ownShown[$submissionId] = array_diff_key($own, $hidden);
    }

    /**
     * Read-only lists of many entries (the reminders page): load the entries, the entries above them and their
     * answers in a few queries instead of a few per entry.
     *
     * @param int[] $submissionIds
     */
    public function prime(array $submissionIds): void
    {
        $db = $this->db;
        $all = [];
        for ($missing = array_map('intval', $submissionIds), $guard = 0; $missing && $guard < 50; $guard++) {
            $missing = array_values(array_unique(array_filter($missing, fn ($id) => $id && !array_key_exists($id, $this->submissions))));
            if (!$missing) {
                break;
            }
            $next = [];
            foreach (array_chunk($missing, 1000) as $chunk) {
                $rows = $db->setQuery($db->getQuery(true)
                    ->select($db->quoteName(['id', 'tournament_id', 'form_definition_id', 'parent_submission_id']))
                    ->from($db->quoteName('#__regforms_submissions'))
                    ->whereIn($db->quoteName('id'), $chunk))->loadObjectList('id') ?: [];
                foreach ($chunk as $id) {
                    $this->submissions[$id] = $rows[$id] ?? null;
                    if (isset($rows[$id])) {
                        $all[] = $id;
                        $next[] = (int) $rows[$id]->parent_submission_id;
                    }
                }
            }
            $missing = $next;
        }
        foreach (array_chunk($all, 1000) as $chunk) {
            $this->answers->prime($chunk);
        }
    }

    /** The entry above (0 for a division entry) */
    public function parentOf(int $submissionId): int
    {
        return (int) ($this->submission($submissionId)->parent_submission_id ?? 0);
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
