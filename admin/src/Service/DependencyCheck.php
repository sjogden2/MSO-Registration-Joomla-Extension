<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Service\ShowRules;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Database\DatabaseInterface;

/**
 * Checks the questions of a tournament's definition that depend on another question: show rules (#6) and
 * answers from an earlier form (#78, `DISPLAY`, field_config.sourceFieldId). Every guard (field save and its
 * preview, reorder, field and form delete, form save) compares the problems before and after the change: a
 * question's own dependency must be sound, and no change may break another's.
 * Design: tech_docs/design/dependent-fields.md, tech_docs/design/parent-fields.md.
 */
final class DependencyCheck
{
    /** @var array<int, array{parent: int, title: string, relationship: string}> */
    public array $forms = [];

    /** @var array<int, array{form: int, sort: int, label: string, type: string, options: string[], showWhen: mixed, source: mixed}> */
    public array $fields = [];

    /** @var array<int, string> fields the schedule configuration points at => what for */
    public array $scheduleRefs = [];

    public static function load(DatabaseInterface $db, int $tournamentId): self
    {
        $check = new self();
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'parent_form_id', 'relationship_type', 'title', 'schedule_config']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId))->loadObjectList() ?: [] as $form) {
            $check->forms[(int) $form->id] = ['parent' => (int) $form->parent_form_id, 'title' => (string) $form->title,
                'relationship' => (string) $form->relationship_type];
            $refs = (json_decode((string) $form->schedule_config, true) ?: [])['fieldRefs'] ?? [];
            foreach (DefinitionReferences::SCHEDULE_REFS as $key => $label) {
                if ((int) ($refs[$key] ?? 0)) {
                    $check->scheduleRefs[(int) $refs[$key]] = $label;
                }
            }
        }
        if (!$check->forms) {
            return $check;
        }
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'form_definition_id', 'sort_order', 'label', 'field_type', 'options', 'field_config']))
            ->from($db->quoteName('#__regforms_form_fields'))
            ->whereIn($db->quoteName('form_definition_id'), array_keys($check->forms))
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadObjectList() ?: [] as $f) {
            $check->fields[(int) $f->id] = self::fieldRow($f->form_definition_id, $f->sort_order, $f->label, $f->field_type, $f->options, $f->field_config);
        }

        return $check;
    }

    /** A field as the check sees it, from stored or posted values (options and config as JSON or arrays). */
    public static function fieldRow(mixed $form, mixed $sort, mixed $label, mixed $type, mixed $options, mixed $config): array
    {
        $options = is_string($options) ? json_decode($options, true) : $options;
        $config = is_string($config) ? json_decode($config, true) : $config;

        return [
            'form' => (int) $form,
            'sort' => (int) $sort,
            'label' => (string) $label,
            'type' => (string) $type,
            'options' => array_map(fn ($o) => trim((string) $o), is_array($options) ? $options : []),
            'showWhen' => is_array($config) ? ($config['showWhen'] ?? null) : null,
            'source' => is_array($config) ? ($config['sourceFieldId'] ?? null) : null,
        ];
    }

    /**
     * Problems of every dependency: [['field' => question id, 'kind' => 'rule'|'source', 'source' => id|0, 'message' => string], ...].
     */
    public function problems(): array
    {
        $out = [];
        foreach ($this->fields as $id => $field) {
            $raw = $field['showWhen'];
            if ($raw !== null && $raw !== [] && $raw !== '') {
                $sourceId = is_array($raw) ? (int) ($raw['fieldId'] ?? 0) : 0;
                $problem = $this->ruleProblem($id, $field, $raw, $sourceId);
                if ($problem !== null) {
                    $out[] = ['field' => $id, 'kind' => 'rule', 'source' => $sourceId,
                        'message' => 'The show rule of "' . $field['label'] . '" (' . $this->formTitle($field['form']) . '): ' . $problem];
                }
            }
            if ($field['type'] === 'DISPLAY') {
                $sourceId = (int) $field['source'];
                $problem = $this->sourceProblem($field, $sourceId);
                if ($problem !== null) {
                    $out[] = ['field' => $id, 'kind' => 'source', 'source' => $sourceId,
                        'message' => 'The answer shown by "' . $field['label'] . '" (' . $this->formTitle($field['form']) . '): ' . $problem];
                }
            }
        }

        return $out;
    }

    private function ruleProblem(int $id, array $field, mixed $raw, int $sourceId): ?string
    {
        if (isset($this->scheduleRefs[$id])) {
            return 'it is the schedule\'s ' . $this->scheduleRefs[$id] . ', which every team needs, so it cannot be shown only for some answers.';
        }
        $rule = ShowRules::rule(['showWhen' => $raw]);
        if ($rule === null) {
            return 'it is incomplete; choose the question, the condition and the choice, or remove the rule.';
        }
        $source = $this->fields[$sourceId] ?? null;
        if ($source === null) {
            return 'the question it depends on no longer exists; choose another or remove the rule.';
        }
        if ($sourceId === $id) {
            return 'a question cannot depend on itself.';
        }
        $sameFormEarlier = $source['form'] === $field['form'] && [$source['sort'], $sourceId] < [$field['sort'], $id];
        if (!$sameFormEarlier && !in_array($source['form'], $this->ancestors($field['form']), true)) {
            return '"' . $source['label'] . '" must be earlier in the same form or on a form above it.';
        }
        $ops = ShowRules::opsFor($source['type']);
        if (!$ops) {
            return '"' . $source['label'] . '" is not a multiple choice, dropdown or checkbox question.';
        }
        if (!in_array($rule['op'], $ops, true)) {
            return 'the condition "' . ShowRules::OPS[$rule['op']] . '" does not fit "' . $source['label'] . '"; use '
                . implode(' or ', array_map(fn ($o) => '"' . ShowRules::OPS[$o] . '"', $ops)) . '.';
        }
        foreach ((array) $rule['value'] as $value) {
            if (!in_array($value, $source['options'], true)) {
                return '"' . $value . '" is not a choice of "' . $source['label'] . '".';
            }
        }

        return null;
    }

    /** An answer from an earlier form: a question with answers, on a form whose entry is saved before this one opens. */
    private function sourceProblem(array $field, int $sourceId): ?string
    {
        if (!$sourceId) {
            return 'choose the question whose answer it shows.';
        }
        $source = $this->fields[$sourceId] ?? null;
        if ($source === null) {
            return 'the question it shows no longer exists; choose another.';
        }
        if (!self::hasAnswers($source['type'])) {
            return '"' . $source['label'] . '" has no answer to show.';
        }
        if (!in_array($source['form'], $this->earlierForms($field['form']), true)) {
            return '"' . $source['label'] . '" is not on an earlier form: only the forms above this one with a linked form on the way down are saved before it opens.';
        }

        return null;
    }

    /** Whether questions of $type store answers (not a header, page break, media or another form's answer). */
    public static function hasAnswers(string $type): bool
    {
        return !in_array($type, SubmissionValidator::DISPLAY_ONLY_TYPES, true);
    }

    /** Ids of the forms above $formId, nearest first. */
    public function ancestors(int $formId): array
    {
        $out = [];
        $parent = $this->forms[$formId]['parent'] ?? 0;
        while ($parent && !in_array($parent, $out, true)) {
            $out[] = $parent;
            $parent = $this->forms[$parent]['parent'] ?? 0;
        }

        return $out;
    }

    /**
     * The earlier forms of $formId, nearest first: the forms above it whose entry is always saved before it opens —
     * those with a linked form on the way down from them to $formId ($formId included). A sub-form's parent is saved
     * in the same click; a linked form opens on its own page after its parent entry exists.
     */
    public function earlierForms(int $formId): array
    {
        $out = [];
        $linked = false;
        $seen = [];
        for ($cur = $formId; $cur && !isset($seen[$cur]); $cur = $parent) {
            $seen[$cur] = true;
            $linked = $linked || ($this->forms[$cur]['relationship'] ?? '') === 'linked';
            $parent = $this->forms[$cur]['parent'] ?? 0;
            if ($parent && $linked) {
                $out[] = $parent;
            }
        }

        return $out;
    }

    public function formTitle(int $formId): string
    {
        return $this->forms[$formId]['title'] ?? 'form ' . $formId;
    }

    /** Messages of the problems in $after that $before does not have (what a change would break). */
    public static function newProblems(array $before, array $after): array
    {
        $old = array_flip(array_column($before, 'message'));

        return array_values(array_unique(array_column(array_filter($after, fn ($p) => !isset($old[$p['message']])), 'message')));
    }

    /**
     * Why saving a field (new: $id 0) as $row may not happen: its own dependencies must be sound, and the change may
     * not break another question's (a removed or renamed choice, a type change, a move).
     */
    public static function fieldSaveRefusals(DatabaseInterface $db, int $tournamentId, int $id, array $row): array
    {
        $check = self::load($db, $tournamentId);
        $before = $check->problems();
        if ($id) {
            $row['sort'] = $check->fields[$id]['sort'] ?? $row['sort'];
            if (($check->fields[$id]['form'] ?? $row['form']) !== $row['form']) {
                $row['sort'] = PHP_INT_MAX;   // moved: last in the new form
            }
        } else {
            $id = PHP_INT_MAX;                // new: after every question
            $row['sort'] = PHP_INT_MAX;
        }
        $check->fields[$id] = $row;
        $after = $check->problems();

        $own = array_column(array_filter($after, fn ($p) => $p['field'] === $id), 'message');

        return array_values(array_unique(array_merge($own, self::newProblems($before, $after))));
    }

    /** Why the fields of a form may not take the order $fieldIds (a question above the one its rule depends on). */
    public static function reorderRefusals(DatabaseInterface $db, int $tournamentId, array $fieldIds): array
    {
        $check = self::load($db, $tournamentId);
        $before = $check->problems();
        foreach (array_values($fieldIds) as $sort => $fid) {
            if (isset($check->fields[(int) $fid])) {
                $check->fields[(int) $fid]['sort'] = $sort;
            }
        }

        return self::newProblems($before, $check->problems());
    }

    /** Why form $formId may not take this parent and relationship: the dependencies it would break. */
    public function formChangeRefusals(int $formId, int $parentId, string $relationship): array
    {
        if (!isset($this->forms[$formId])) {
            return [];   // a new form has no questions yet
        }
        $before = $this->problems();
        $this->forms[$formId]['parent'] = $relationship === 'root' ? 0 : $parentId;
        $this->forms[$formId]['relationship'] = $relationship;

        return self::newProblems($before, $this->problems());
    }

    /** Questions outside $fieldIds that depend on one of them: [message, ...] (deleting them is refused). */
    public function dependantsOf(array $fieldIds): array
    {
        $gone = array_flip(array_map('intval', $fieldIds));
        $out = [];
        foreach ($this->fields as $id => $field) {
            if (isset($gone[$id])) {
                continue;
            }
            $raw = $field['showWhen'];
            $source = is_array($raw) ? (int) ($raw['fieldId'] ?? 0) : 0;
            if (isset($gone[$source])) {
                $out[] = '"' . $field['label'] . '" (' . $this->formTitle($field['form']) . ') is shown only when "'
                    . $this->fields[$source]['label'] . '" ' . (ShowRules::OPS[$raw['op'] ?? ''] ?? '…') . ' ' . ShowRules::valueText($raw['value'] ?? '') . '.';
            }
            $shown = $field['type'] === 'DISPLAY' ? (int) $field['source'] : 0;
            if (isset($gone[$shown])) {
                $out[] = '"' . $field['label'] . '" (' . $this->formTitle($field['form']) . ') shows the answer to "' . $this->fields[$shown]['label'] . '".';
            }
        }

        return $out;
    }

    /** Questions that depend on one of $fieldIds, outside them: [message, ...] (deleting them is refused). */
    public static function deleteRefusals(DatabaseInterface $db, int $tournamentId, array $fieldIds): array
    {
        return self::load($db, $tournamentId)->dependantsOf($fieldIds);
    }

    /** Field ids of the forms $formIds. */
    public function fieldsOfForms(array $formIds): array
    {
        $formIds = array_flip(array_map('intval', $formIds));

        return array_keys(array_filter($this->fields, fn ($f) => isset($formIds[$f['form']])));
    }
}
