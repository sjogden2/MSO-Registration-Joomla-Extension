<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/**
 * Show rules (#6): "Show only when <source question> is / is not / includes / does not include <option>",
 * stored as field_config.showWhen. On a multi-column question (13b step 5) the rule names a column too
 * ("column": its id) and tests that column's cell of the answer's row; the readers attach the source's table
 * ("table") so matches() can find the cell. Joomla-free apart from its wording (Text); the twin media/js/show-rules.js is held to the same cases
 * (tests/Unit/show-rule-cases.json). Design: tech_docs/design/dependent-fields.md.
 */
final class ShowRules
{
    /** Condition => the language key of its wording */
    public const OPS = ['is' => 'COM_REGFORMS_RULE_OP_IS', 'is_not' => 'COM_REGFORMS_RULE_OP_IS_NOT', 'includes' => 'COM_REGFORMS_RULE_OP_INCLUDES',
        'excludes' => 'COM_REGFORMS_RULE_OP_EXCLUDES', 'matches' => 'COM_REGFORMS_RULE_OP_MATCHES', 'not_matches' => 'COM_REGFORMS_RULE_OP_NOT_MATCHES'];

    /** A condition's wording ("does not include"); an unknown one as it is */
    public static function opName(string $op): string
    {
        return isset(self::OPS[$op]) ? Text::_(self::OPS[$op]) : $op;
    }

    /** Condition => wording */
    public static function opNames(): array
    {
        return array_map(fn ($key) => Text::_($key), self::OPS);
    }

    /** Conditions whose value is a set of choices (the ticked boxes, in any order) */
    public const SET_OPS = ['matches', 'not_matches'];

    /** Source question types and their conditions */
    private const OPS_FOR = [
        'MULTIPLE_CHOICE' => ['is', 'is_not'],
        'LIST' => ['is', 'is_not'],
        'DROPDOWN' => ['is', 'is_not'],
        'CHECKBOX' => ['includes', 'excludes', 'matches', 'not_matches'],
        'MULTI_COLUMN' => ['is', 'is_not'],
    ];

    /** The conditions a question of $type offers as a source ([] = it cannot be a source). */
    public static function opsFor(string $type): array
    {
        return self::OPS_FOR[$type] ?? [];
    }

    /**
     * The rule in a field's config (array or JSON), or null when there is none or it is incomplete
     * (an incomplete rule shows its question; the editors flag it).
     *
     * @return array{fieldId: int, op: string, value: string|string[], column?: int}|null  value: a list for SET_OPS;
     *         column: the multi-column question's column the rule tests
     */
    public static function rule(mixed $fieldConfig): ?array
    {
        if (is_string($fieldConfig)) {
            $fieldConfig = json_decode($fieldConfig, true);
        }
        $r = is_array($fieldConfig) ? ($fieldConfig['showWhen'] ?? null) : null;
        if (!is_array($r)) {
            return null;
        }
        $fieldId = (int) ($r['fieldId'] ?? 0);
        $op = (string) ($r['op'] ?? '');
        $raw = $r['value'] ?? null;
        if (in_array($op, self::SET_OPS, true)) {
            $list = is_array($raw) ? $raw : (is_scalar($raw) ? [$raw] : []);
            $value = array_values(array_unique(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $list), fn ($v) => $v !== '')));
        } else {
            $value = is_scalar($raw) ? trim((string) $raw) : '';
        }
        if ($fieldId <= 0 || !isset(self::OPS[$op]) || $value === '' || $value === []) {
            return null;
        }
        $column = (int) ($r['column'] ?? 0);

        return ['fieldId' => $fieldId, 'op' => $op, 'value' => $value] + ($column > 0 ? ['column' => $column] : []);
    }

    /** Whether an answer of the source shows the question. An unanswered source never does. */
    public static function matches(array $rule, ?string $answer): bool
    {
        // A multi-column source: the answer (its key or stored row) stands for the rule's column of that row
        if (isset($rule['column'], $rule['table'])) {
            $answer = MultiColumn::cell($rule['table'], (string) $answer, (int) $rule['column']);
        }
        $answer = trim((string) $answer);
        if ($answer === '') {
            return false;
        }
        $ticked = array_map('trim', explode(' | ', $answer));
        if (in_array($rule['op'], self::SET_OPS, true)) {
            $same = !array_diff($ticked, $rule['value']) && !array_diff($rule['value'], $ticked);

            return $rule['op'] === 'matches' ? $same : !$same;
        }
        $picked = in_array($rule['op'], ['includes', 'excludes'], true)
            ? in_array($rule['value'], $ticked, true)
            : $answer === $rule['value'];

        return in_array($rule['op'], ['is', 'includes'], true) ? $picked : !$picked;
    }

    /**
     * The order the rules of a form are evaluated in: each question after the question its rule depends on, which may
     * come anywhere in the form (N26). The rules on a cycle are left out (null: shown); the admin refuses cycles, so
     * only a definition changed outside it has one.
     *
     * @param array $fields [[field id, rule|null], ...] in form order
     * @return array [[field id, rule|null], ...]
     */
    public static function evaluationOrder(array $fields): array
    {
        $rules = [];
        foreach ($fields as [$id, $rule]) {
            $rules[(int) $id] = $rule;
        }
        $onCycle = [];
        foreach ($rules as $id => $rule) {
            $seen = [];
            for ($cur = $id; ($rules[$cur] ?? null) !== null && !isset($seen[$cur]);) {
                $seen[$cur] = true;
                $cur = (int) $rules[$cur]['fieldId'];
                if ($cur === $id) {
                    $onCycle[$id] = true;
                    break;
                }
            }
        }
        foreach ($onCycle as $id => $_) {
            $rules[$id] = null;
        }
        $out = [];
        $done = [];
        foreach ($rules as $id => $rule) {
            // The question, then the questions of this form its rule depends on, evaluated from the last one back
            $chain = [];
            for ($cur = $id; array_key_exists($cur, $rules) && !isset($done[$cur]); $cur = (int) $rules[$cur]['fieldId']) {
                $chain[] = $cur;
                $done[$cur] = true;
                if ($rules[$cur] === null) {
                    break;
                }
            }
            foreach (array_reverse($chain) as $cur) {
                $out[] = [$cur, $rules[$cur]];
            }
        }

        return $out;
    }

    /**
     * Which questions of a form are shown.
     *
     * @param array $fields  [[field id, rule|null], ...] in form order
     * @param array $answers field id => answer: this form's answers and its parent forms'
     * @return array<int, bool> field id => shown, in form order. A hidden question counts as unanswered for the ones that
     *                          depend on it.
     */
    public static function visibility(array $fields, array $answers): array
    {
        $effective = [];
        foreach ($answers as $id => $answer) {
            $effective[(int) $id] = (string) $answer;
        }
        $shown = array_fill_keys(array_map(fn ($f) => (int) $f[0], $fields), true);
        foreach (self::evaluationOrder($fields) as [$id, $rule]) {
            $shown[$id] = $rule === null || self::matches($rule, $effective[(int) $rule['fieldId']] ?? '');
            if (!$shown[$id]) {
                $effective[$id] = '';
            }
        }

        return $shown;
    }

    /** plannedVisibility() states */
    public const SHOWN = 'shown';
    public const HIDDEN = 'hidden';
    public const ASSUMED = 'assumed';

    /**
     * Which questions will be shown, for planning ahead (the Schedule Solver): like visibility(), but where a rule
     * depends on a question with no answer yet, the question is assumed shown (the worst case: the answer may still
     * come) instead of hidden. A rule whose source is hidden hides its question for certain.
     *
     * @param array $fields   [[field id, rule|null], ...] in form order
     * @param array $answers  field id => stored answer, this form's and the forms' above
     * @param array $above    field id => state, from this call for the forms above
     * @param array $unknown  out: field id => the unanswered question an ASSUMED state rests on
     * @return array<int, string> field id => SHOWN | HIDDEN | ASSUMED, in form order
     */
    public static function plannedVisibility(array $fields, array $answers, array $above = [], array &$unknown = []): array
    {
        $state = [];
        foreach ($above as $id => $s) {
            $state[(int) $id] = $s;
        }
        $out = array_fill_keys(array_map(fn ($f) => (int) $f[0], $fields), self::SHOWN);
        foreach (self::evaluationOrder($fields) as [$id, $rule]) {
            if ($rule === null) {
                $s = self::SHOWN;
            } else {
                $source = (int) $rule['fieldId'];
                $sourceState = $state[$source] ?? self::SHOWN;
                $answer = trim((string) ($answers[$source] ?? ''));
                if ($sourceState === self::HIDDEN) {
                    $s = self::HIDDEN;
                } elseif ($answer === '') {
                    $s = self::ASSUMED;
                    $unknown[$id] = $source;
                } elseif (!self::matches($rule, $answer)) {
                    $s = self::HIDDEN;   // also when the source is only assumed shown: hidden either way
                } elseif ($sourceState === self::ASSUMED) {
                    $s = self::ASSUMED;
                    $unknown[$id] = $unknown[$source] ?? $source;   // $unknown of the forms above: pass the same array
                } else {
                    $s = self::SHOWN;
                }
            }
            $state[$id] = $out[$id] = $s;
        }

        return $out;
    }

    /** 'Shown when “Student Grade” is “5th grade”' */
    public static function describe(array $rule, string $sourceLabel): string
    {
        return Text::sprintf('COM_REGFORMS_RULE_SHOWN_WHEN', $sourceLabel, self::opName((string) $rule['op']), self::valueText($rule['value']));
    }

    /** “Rocks” or “Rocks” + “Birds” */
    public static function valueText(mixed $value): string
    {
        return implode(' + ', array_map(fn ($v) => Text::sprintf('COM_REGFORMS_QUOTED', $v), (array) $value));
    }
}
