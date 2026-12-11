<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Service\ShowRules;
use Joomla\Database\DatabaseInterface;

/**
 * Checks the show rules of a tournament's definition (#6): what is wrong with each rule, so a save can be
 * refused when it would break one. Every guard (field save, reorder, field and form delete) compares the
 * problems before and after the change: a field's own rule must be sound, and no change may break another's.
 * Design: tech_docs/design/dependent-fields.md.
 */
final class ShowRuleCheck
{
    /** @var array<int, array{parent: int, title: string}> */
    public array $forms = [];

    /** @var array<int, array{form: int, sort: int, label: string, type: string, options: string[], showWhen: mixed}> */
    public array $fields = [];

    /** @var array<int, string> fields the schedule configuration points at => what for */
    public array $scheduleRefs = [];

    public static function load(DatabaseInterface $db, int $tournamentId): self
    {
        $check = new self();
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'parent_form_id', 'title', 'schedule_config']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId))->loadObjectList() ?: [] as $form) {
            $check->forms[(int) $form->id] = ['parent' => (int) $form->parent_form_id, 'title' => (string) $form->title];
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
        ];
    }

    /**
     * Problems of every rule: [['field' => carrier id, 'source' => source id|0, 'message' => string], ...].
     * $scheduleRules: SCHEDULE questions may carry a rule.
     */
    public function problems(bool $scheduleRules = false): array
    {
        $out = [];
        foreach ($this->fields as $id => $field) {
            $raw = $field['showWhen'];
            if ($raw === null || $raw === [] || $raw === '') {
                continue;
            }
            $sourceId = is_array($raw) ? (int) ($raw['fieldId'] ?? 0) : 0;
            $problem = $this->problem($id, $field, $raw, $sourceId, $scheduleRules);
            if ($problem !== null) {
                $out[] = ['field' => $id, 'source' => $sourceId, 'message' => 'The show rule of "' . $field['label'] . '" (' . $this->formTitle($field['form']) . '): ' . $problem];
            }
        }

        return $out;
    }

    private function problem(int $id, array $field, mixed $raw, int $sourceId, bool $scheduleRules): ?string
    {
        if (isset($this->scheduleRefs[$id])) {
            return 'it is the schedule\'s ' . $this->scheduleRefs[$id] . ', which every team needs, so it cannot be shown only for some answers.';
        }
        if ($field['type'] === 'SCHEDULE' && !$scheduleRules) {
            return 'Schedule questions cannot have a show rule yet.';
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

    /** Ids of the forms above $formId. */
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

    private function formTitle(int $formId): string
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
     * Why saving a field (new: $id 0) as $row may not happen: its own rule must be sound, and the change may
     * not break another question's rule (a removed or renamed choice, a type change, a move).
     */
    public static function fieldSaveRefusals(DatabaseInterface $db, int $tournamentId, int $id, array $row, bool $scheduleRules = false): array
    {
        $check = self::load($db, $tournamentId);
        $before = $check->problems($scheduleRules);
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
        $after = $check->problems($scheduleRules);

        $own = array_column(array_filter($after, fn ($p) => $p['field'] === $id), 'message');

        return array_values(array_unique(array_merge($own, self::newProblems($before, $after))));
    }

    /** Why the fields of a form may not take the order $fieldIds (a question above the one its rule depends on). */
    public static function reorderRefusals(DatabaseInterface $db, int $tournamentId, array $fieldIds, bool $scheduleRules = false): array
    {
        $check = self::load($db, $tournamentId);
        $before = $check->problems($scheduleRules);
        foreach (array_values($fieldIds) as $sort => $fid) {
            if (isset($check->fields[(int) $fid])) {
                $check->fields[(int) $fid]['sort'] = $sort;
            }
        }

        return self::newProblems($before, $check->problems($scheduleRules));
    }

    /** Questions whose rule depends on one of $fieldIds, outside them: [message, ...] (deleting is refused). */
    public static function deleteRefusals(DatabaseInterface $db, int $tournamentId, array $fieldIds): array
    {
        $check = self::load($db, $tournamentId);
        $gone = array_flip(array_map('intval', $fieldIds));
        $out = [];
        foreach ($check->fields as $id => $field) {
            $raw = $field['showWhen'];
            $source = is_array($raw) ? (int) ($raw['fieldId'] ?? 0) : 0;
            if (!isset($gone[$id]) && isset($gone[$source])) {
                $out[] = '"' . $field['label'] . '" (' . $check->formTitle($field['form']) . ') is shown only when "'
                    . $check->fields[$source]['label'] . '" ' . (ShowRules::OPS[$raw['op'] ?? ''] ?? '…') . ' ' . ShowRules::valueText($raw['value'] ?? '') . '.';
            }
        }

        return $out;
    }

    /** Field ids of the forms $formIds. */
    public function fieldsOfForms(array $formIds): array
    {
        $formIds = array_flip(array_map('intval', $formIds));

        return array_keys(array_filter($this->fields, fn ($f) => isset($formIds[$f['form']])));
    }
}
