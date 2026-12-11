<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * Show rules (#6): "Show only when <source question> is / is not / includes / does not include <option>",
 * stored as field_config.showWhen. Joomla-free; the twin media/js/show-rules.js is held to the same cases
 * (tests/Unit/show-rule-cases.json). Design: tech_docs/design/dependent-fields.md.
 */
final class ShowRules
{
    /** Condition => wording */
    public const OPS = ['is' => 'is', 'is_not' => 'is not', 'includes' => 'includes', 'excludes' => 'does not include',
        'matches' => 'matches exactly', 'not_matches' => 'does not match exactly'];

    /** Conditions whose value is a set of choices (the ticked boxes, in any order) */
    public const SET_OPS = ['matches', 'not_matches'];

    /** Source question types and their conditions */
    private const OPS_FOR = [
        'MULTIPLE_CHOICE' => ['is', 'is_not'],
        'LIST' => ['is', 'is_not'],
        'DROPDOWN' => ['is', 'is_not'],
        'CHECKBOX' => ['includes', 'excludes', 'matches', 'not_matches'],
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
     * @return array{fieldId: int, op: string, value: string|string[]}|null  value: a list for SET_OPS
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

        return ['fieldId' => $fieldId, 'op' => $op, 'value' => $value];
    }

    /** Whether an answer of the source shows the question. An unanswered source never does. */
    public static function matches(array $rule, ?string $answer): bool
    {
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
     * Which questions of a form are shown.
     *
     * @param array $fields  [[field id, rule|null], ...] in form order
     * @param array $answers field id => answer: this form's answers and its parent forms'
     * @return array<int, bool> field id => shown. A hidden question counts as unanswered for the ones after it.
     */
    public static function visibility(array $fields, array $answers): array
    {
        $effective = [];
        foreach ($answers as $id => $answer) {
            $effective[(int) $id] = (string) $answer;
        }
        $shown = [];
        foreach ($fields as [$id, $rule]) {
            $id = (int) $id;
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
     * @return array<int, string> field id => SHOWN | HIDDEN | ASSUMED
     */
    public static function plannedVisibility(array $fields, array $answers, array $above = [], array &$unknown = []): array
    {
        $state = [];
        foreach ($above as $id => $s) {
            $state[(int) $id] = $s;
        }
        $out = [];
        foreach ($fields as [$id, $rule]) {
            $id = (int) $id;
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

    /** 'Shown when "Student Grade" is "5th grade"' */
    public static function describe(array $rule, string $sourceLabel): string
    {
        return 'Shown when "' . $sourceLabel . '" ' . (self::OPS[$rule['op']] ?? $rule['op']) . ' ' . self::valueText($rule['value']);
    }

    /** "Rocks" or "Rocks" + "Birds" */
    public static function valueText(mixed $value): string
    {
        return implode(' + ', array_map(fn ($v) => '"' . $v . '"', (array) $value));
    }
}
