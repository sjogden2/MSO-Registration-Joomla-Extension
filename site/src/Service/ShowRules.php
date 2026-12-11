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
    public const OPS = ['is' => 'is', 'is_not' => 'is not', 'includes' => 'includes', 'excludes' => 'does not include'];

    /** Source question types and their conditions */
    private const OPS_FOR = [
        'MULTIPLE_CHOICE' => ['is', 'is_not'],
        'LIST' => ['is', 'is_not'],
        'DROPDOWN' => ['is', 'is_not'],
        'CHECKBOX' => ['includes', 'excludes'],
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
     * @return array{fieldId: int, op: string, value: string}|null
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
        $value = is_scalar($r['value'] ?? null) ? trim((string) $r['value']) : '';
        if ($fieldId <= 0 || !isset(self::OPS[$op]) || $value === '') {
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
        $picked = in_array($rule['op'], ['includes', 'excludes'], true)
            ? in_array($rule['value'], array_map('trim', explode(' | ', $answer)), true)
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

    /** 'Shown when "Student Grade" is "5th grade"' */
    public static function describe(array $rule, string $sourceLabel): string
    {
        return 'Shown when "' . $sourceLabel . '" ' . (self::OPS[$rule['op']] ?? $rule['op']) . ' "' . $rule['value'] . '"';
    }
}
