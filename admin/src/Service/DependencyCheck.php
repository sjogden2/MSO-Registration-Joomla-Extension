<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Administrator\Model\FormfieldModel;
use Joomla\Component\Regforms\Site\Service\FillFrom;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\ShowRules;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;
use Joomla\Database\DatabaseInterface;

/**
 * Checks the questions of a tournament's definition that depend on another question: show rules (#6) and
 * Fill from an earlier form (#79, field_config.fillFrom). Every guard (field save and its
 * preview, field and form delete, form save) compares the problems before and after the change: a
 * question's own dependency must be sound, and no change may break another's.
 * Design: tech_docs/design/dependent-fields.md, tech_docs/design/parent-fields.md.
 */
final class DependencyCheck
{
    /** @var array<int, array{parent: int, title: string, relationship: string}> */
    public array $forms = [];

    /** @var array<int, array{form: int, sort: int, label: string, type: string, options: string[], showWhen: mixed, fill: ?array}> */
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
                    $check->scheduleRefs[(int) $refs[$key]] = Text::_($label);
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
            'table' => $type === MultiColumn::TYPE ? MultiColumn::table(is_array($config) ? $config : []) : null,
            'fill' => is_array($config) ? FillFrom::of($config) ?? (array_key_exists('fillFrom', $config) ? ['fieldId' => 0, 'mode' => 'start'] : null) : null,
        ];
    }

    /**
     * Problems of every dependency: [['field' => question id, 'kind' => 'rule'|'fill', 'source' => id|0, 'message' => string], ...].
     */
    public function problems(): array
    {
        $out = [];
        foreach ($this->fields as $id => $field) {
            $raw = $field['showWhen'];
            if ($raw !== null && $raw !== [] && $raw !== '') {
                $sourceId = is_array($raw) ? (int) ($raw['fieldId'] ?? 0) : 0;
                $cycle = null;
                $problem = $this->ruleProblem($id, $field, $raw, $sourceId, $cycle);
                if ($problem !== null) {
                    $out[] = ['field' => $id, 'kind' => 'rule', 'source' => $sourceId,
                        'message' => Text::sprintf('COM_REGFORMS_DEP_RULE_OF', $field['label'], $this->formTitle($field['form']), $problem)]
                        + ($cycle ? ['cycle' => $cycle] : []);
                }
            }
            if ($field['fill'] !== null) {
                $sourceId = $field['fill']['fieldId'];
                $problem = $this->fillProblem($field, $sourceId, $field['fill']['mode']);
                if ($problem !== null) {
                    $out[] = ['field' => $id, 'kind' => 'fill', 'source' => $sourceId,
                        'message' => Text::sprintf('COM_REGFORMS_DEP_PREFILL_OF', $field['label'], $this->formTitle($field['form']), $problem)];
                }
            }
        }

        return $out;
    }

    /** @param ?array $cycle out: the ids of the questions on the cycle (sorted), when the rule closes one */
    private function ruleProblem(int $id, array $field, mixed $raw, int $sourceId, ?array &$cycle = null): ?string
    {
        if (isset($this->scheduleRefs[$id])) {
            return Text::sprintf('COM_REGFORMS_DEP_RULE_SCHEDULE_REF', $this->scheduleRefs[$id]);
        }
        $rule = ShowRules::rule(['showWhen' => $raw]);
        if ($rule === null) {
            return Text::_('COM_REGFORMS_DEP_RULE_INCOMPLETE');
        }
        $source = $this->fields[$sourceId] ?? null;
        if ($source === null) {
            return Text::_('COM_REGFORMS_DEP_RULE_SOURCE_GONE');
        }
        if ($sourceId === $id) {
            return Text::_('COM_REGFORMS_DEP_RULE_SELF');
        }
        // Anywhere in the same form (N26) or on a form above: a form below is filled after this one
        if ($source['form'] !== $field['form'] && !in_array($source['form'], $this->ancestors($field['form']), true)) {
            return Text::sprintf('COM_REGFORMS_DEP_RULE_FORM', $source['label']);
        }
        $chain = $this->ruleChain($sourceId);
        $back = array_search($id, $chain, true);
        if ($back !== false) {
            $through = array_slice($chain, 0, $back);
            $cycle = array_merge([$id], $through);
            sort($cycle);

            return Text::sprintf('COM_REGFORMS_DEP_RULE_CYCLE', implode('” → “', array_map(fn ($f) => $this->fields[$f]['label'], $through)));
        }
        if (($source['fill']['mode'] ?? '') === 'display') {
            $shown = $this->fields[$source['fill']['fieldId']] ?? null;
            return $shown ? Text::sprintf('COM_REGFORMS_DEP_RULE_DISPLAY_ONLY_OF', $source['label'], $shown['label'], $this->formTitle($shown['form']))
                : Text::sprintf('COM_REGFORMS_DEP_RULE_DISPLAY_ONLY', $source['label']);
        }
        $ops = ShowRules::opsFor($source['type']);
        if (!$ops) {
            return Text::sprintf('COM_REGFORMS_DEP_RULE_SOURCE_TYPE', $source['label']);
        }
        if (!in_array($rule['op'], $ops, true)) {
            return Text::sprintf('COM_REGFORMS_DEP_RULE_OP', ShowRules::opName($rule['op']), $source['label'], implode('” or “', array_map(fn ($o) => ShowRules::opName($o), $ops)));
        }
        // A multi-column question: the rule tests one of its columns (13b step 5)
        if ($source['table'] !== null) {
            $column = isset($rule['column']) ? MultiColumn::column($source['table'], $rule['column']) : null;
            if (!isset($rule['column'])) {
                return Text::sprintf('COM_REGFORMS_DEP_RULE_COLUMN', $source['label']);
            }
            if ($column === null) {
                return Text::sprintf('COM_REGFORMS_DEP_RULE_COLUMN_GONE', $source['label']);
            }
            if (!in_array($rule['value'], MultiColumn::columnValues($source['table'], $column['id']), true)) {
                return Text::sprintf('COM_REGFORMS_DEP_RULE_NOT_IN_COLUMN', $rule['value'], $column['label'], $source['label']);
            }

            return null;
        }
        if (isset($rule['column'])) {
            return Text::sprintf('COM_REGFORMS_DEP_RULE_NO_COLUMNS', $source['label']);
        }
        foreach ((array) $rule['value'] as $value) {
            if (!in_array($value, $this->choicesOf($sourceId), true)) {
                return Text::sprintf('COM_REGFORMS_DEP_RULE_NOT_A_CHOICE', $value, $source['label']);
            }
        }

        return null;
    }

    /** The question a rule depends on as people read it: "Team", or "Team — Role" for a column of a multi-column question. */
    public function ruleSourceLabel(array $rule): ?string
    {
        $source = $this->fields[(int) $rule['fieldId']] ?? null;
        if ($source === null) {
            return null;
        }
        $column = isset($rule['column']) && $source['table'] !== null ? MultiColumn::column($source['table'], (int) $rule['column']) : null;

        return $source['label'] . ($column !== null ? ' — ' . $column['label'] : '');
    }

    /** $fieldId, then the question its show rule depends on, and so on: until a question without one, or a repeat. */
    private function ruleChain(int $fieldId): array
    {
        $chain = [];
        for ($cur = $fieldId; isset($this->fields[$cur]) && !in_array($cur, $chain, true);) {
            $chain[] = $cur;
            $raw = $this->fields[$cur]['showWhen'];
            $cur = is_array($raw) ? (int) ($raw['fieldId'] ?? 0) : 0;
        }

        return $chain;
    }

    /** Whether the show rule of $fieldId depends on $on, directly or through other rules (the editor leaves those out). */
    public function dependsOn(int $fieldId, int $on): bool
    {
        return $fieldId !== $on && in_array($on, $this->ruleChain($fieldId), true);
    }

    /** The choices of a question: a Write back or Display only question has those of the question it comes from. */
    public function choicesOf(int $fieldId): array
    {
        $field = $this->fields[$fieldId] ?? null;
        if ($field && FillFrom::isOneCopy($field['fill'])) {
            return $this->fields[$field['fill']['fieldId']]['options'] ?? [];
        }

        return $field['options'] ?? [];
    }

    /** Fill from: a question with answers, of the same type, on a form whose entry is saved before this one opens. */
    private function fillProblem(array $field, int $sourceId, string $mode): ?string
    {
        if (!self::hasAnswers($field['type'])) {
            return Text::sprintf('COM_REGFORMS_DEP_FILL_NO_ANSWER', self::article(self::typeLabel($field['type'])));
        }
        if (!$sourceId) {
            return Text::_('COM_REGFORMS_DEP_FILL_NONE');
        }
        $source = $this->fields[$sourceId] ?? null;
        if ($source === null) {
            return Text::_('COM_REGFORMS_DEP_FILL_GONE');
        }
        if (!self::hasAnswers($source['type'])) {
            return Text::sprintf('COM_REGFORMS_DEP_FILL_SOURCE_NO_ANSWER', $source['label']);
        }
        if (!in_array($source['form'], $this->earlierForms($field['form']), true)) {
            return Text::sprintf('COM_REGFORMS_DEP_FILL_NOT_EARLIER', $source['label']);
        }
        if ($source['type'] !== $field['type']) {
            return Text::sprintf('COM_REGFORMS_DEP_FILL_TYPE', $source['label'], self::article(self::typeLabel($source['type'])), self::typeLabel($field['type']));
        }
        if ($field['type'] === MultiColumn::TYPE && !FillFrom::sameColumns($field['table'] ?? [], $source['table'] ?? [])) {
            return Text::sprintf('COM_REGFORMS_DEP_FILL_COLUMNS', $source['label']);
        }
        if (!isset(FillFrom::MODES[$mode])) {
            return Text::sprintf('COM_REGFORMS_DEP_FILL_MODE', implode('”, “', FillFrom::modeNames()));
        }
        if (FillFrom::isOneCopy(['fieldId' => $sourceId, 'mode' => $mode])) {
            // One copy: the answer lives on the question it comes from, never on another copy
            if (FillFrom::isOneCopy($source['fill'])) {
                $origin = $this->fields[$source['fill']['fieldId']] ?? null;
                return $origin ? Text::sprintf('COM_REGFORMS_DEP_FILL_CHAIN_OF', $source['label'], $origin['label'], $this->formTitle($origin['form']))
                    : Text::sprintf('COM_REGFORMS_DEP_FILL_CHAIN', $source['label']);
            }
            if ($mode === 'writeback' && $field['type'] === 'SCHEDULE') {
                return Text::_('COM_REGFORMS_DEP_FILL_SCHEDULE_WRITEBACK');
            }
        }

        return null;
    }

    private static function typeLabel(string $type): string
    {
        return FormfieldModel::getFieldTypes()[$type]['label'] ?? $type;
    }

    private static function article(string $label): string
    {
        return (preg_match('/^[AEIOU]/i', $label) ? 'an ' : 'a ') . $label;
    }

    /** Whether questions of $type store answers (not a header, page break or media). */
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
        $id = $id ?: PHP_INT_MAX;   // new: an id no question has
        $check->fields[$id] = $row;
        $after = $check->problems();

        $own = array_column(array_filter($after, fn ($p) => $p['field'] === $id), 'message');
        // A cycle this save closes is named once, from this question
        $others = array_filter($after, fn ($p) => $p['field'] !== $id && !in_array($id, $p['cycle'] ?? [], true));

        return array_values(array_unique(array_merge($own, self::newProblems($before, $others))));
    }

    /** Why form $formId may not take this parent and relationship: the dependencies it would break. */
    public function formChangeRefusals(int $formId, int $parentId, string $relationship): array
    {
        if (!isset($this->forms[$formId])) {
            return [];   // a new form has no questions yet
        }
        $before = $this->problems();
        $this->forms[$formId]['parent'] = $relationship === 'division' ? 0 : $parentId;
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
                $out[] = Text::sprintf('COM_REGFORMS_DEP_SHOWN_ONLY_WHEN', $field['label'], $this->formTitle($field['form']),
                    $this->ruleSourceLabel($raw + ['fieldId' => $source]) ?? $this->fields[$source]['label'], isset(ShowRules::OPS[$raw['op'] ?? '']) ? ShowRules::opName($raw['op']) : '…', ShowRules::valueText($raw['value'] ?? ''));
            }
            $filled = (int) ($field['fill']['fieldId'] ?? 0);
            if (isset($gone[$filled])) {
                $out[] = Text::sprintf('COM_REGFORMS_DEP_FILLS_FROM', $field['label'], $this->formTitle($field['form']), $this->fields[$filled]['label']);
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
