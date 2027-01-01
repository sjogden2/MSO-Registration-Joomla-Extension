<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

/**
 * Fill from an earlier form (#79): a question set to take the answer of a question on a form above it
 * (field_config.fillFrom = {fieldId, mode}). The checks on the setting are in DependencyCheck (admin); the page
 * fills in FormModel::getFormStructure(). Design: tech_docs/design/parent-fields.md.
 */
final class FillFrom
{
    /** mode => the language key of what the admin sees (design, "Revision 2026-12-11") */
    public const MODES = ['start' => 'COM_REGFORMS_FILL_START', 'display' => 'COM_REGFORMS_FILL_DISPLAY', 'writeback' => 'COM_REGFORMS_FILL_WRITEBACK'];

    /** mode => its name */
    public static function modeNames(): array
    {
        return array_map(fn ($key) => Text::_($key), self::MODES);
    }

    /** Choice types: a value fills only when each of its choices is one of the question's (the validator's rule). */
    private const SINGLE_CHOICE = ['MULTIPLE_CHOICE', 'LIST', 'DROPDOWN'];
    private const MULTI_CHOICE = ['CHECKBOX', 'RANK'];

    /** The setting of a question: ['fieldId' => int, 'mode' => string], or null when it has none. */
    public static function of(array|string|null $config): ?array
    {
        $config = is_string($config) ? json_decode($config, true) : $config;
        $fill = is_array($config) ? ($config['fillFrom'] ?? null) : null;
        if (!is_array($fill)) {
            return null;
        }

        return ['fieldId' => (int) ($fill['fieldId'] ?? 0), 'mode' => (string) ($fill['mode'] ?? 'start')];
    }

    /**
     * Display only and Write back keep one copy: the question has no answer of its own, it reads (and Write back
     * writes) the answer of the earlier entry (Answers).
     */
    public static function isOneCopy(?array $fill): bool
    {
        return $fill !== null && in_array($fill['mode'], ['display', 'writeback'], true);
    }

    /**
     * Fill from between multi-column questions (13b step 5c, M7): both have the same column codes (in any order) and
     * the same key column (by code), so an answer means the same row in both.
     */
    public static function sameColumns(array $table, array $source): bool
    {
        $codes = fn (array $t) => array_column($t['columns'] ?? [], 'code');
        $keyCode = fn (array $t) => MultiColumn::column($t, (int) ($t['key'] ?? 0))['code'] ?? null;
        $a = $codes($table);
        $b = $codes($source);
        sort($a);
        sort($b);

        return $a === $b && $keyCode($table) === $keyCode($source);
    }

    /** Whether $value can be this question's answer: for choice questions, every choice is one of $options. */
    public static function fits(string $type, string $value, array $options): bool
    {
        $options = array_map(fn ($o) => trim((string) $o), $options);
        if (in_array($type, self::SINGLE_CHOICE, true)) {
            return trim($value) === '' || in_array(trim($value), $options, true);
        }
        if (in_array($type, self::MULTI_CHOICE, true)) {
            return trim($value) === '' || !array_diff(array_map('trim', explode(' | ', $value)), $options);
        }

        return true;
    }

    /**
     * The conversion of the code-matching autofill (before 1.26.0): every question of a linked form gets Starting
     * value from the nearest form above with a question of the same code — the question code matching filled it
     * from — when both have answers and the same type. Questions with Fill from are left alone (repeatable).
     *
     * @param array $forms [form id => ['parent' => id, 'relationship' => string, 'fields' => [id => ['code', 'type', 'hasFill' => bool]]]]
     * @return array{set: array<int, int>, mismatch: array<int, array{field: int, source: int}>} question => source; pairs of different types
     */
    public static function migrateRows(array $forms): array
    {
        $out = ['set' => [], 'mismatch' => []];
        foreach ($forms as $formId => $form) {
            if ($form['relationship'] !== 'linked') {
                continue;
            }
            foreach ($form['fields'] as $id => $field) {
                if ($field['hasFill'] || in_array($field['type'], SubmissionValidator::DISPLAY_ONLY_TYPES, true)) {
                    continue;
                }
                $source = 0;
                for ($p = $form['parent'], $seen = []; $p && isset($forms[$p]) && !isset($seen[$p]); $p = $forms[$p]['parent']) {
                    $seen[$p] = true;
                    foreach ($forms[$p]['fields'] as $sid => $s) {
                        if ($s['code'] === $field['code']) {
                            $source = $sid;
                            break 2;
                        }
                    }
                }
                if (!$source) {
                    continue;
                }
                $sourceType = self::typeOf($forms, $source);
                if (in_array($sourceType, SubmissionValidator::DISPLAY_ONLY_TYPES, true)) {
                    continue;   // it had no answer to fill
                }
                if ($sourceType !== $field['type']) {
                    $out['mismatch'][] = ['field' => $id, 'source' => $source];
                    continue;
                }
                $out['set'][$id] = $source;
            }
        }

        return $out;
    }

    private static function typeOf(array $forms, int $fieldId): string
    {
        foreach ($forms as $form) {
            if (isset($form['fields'][$fieldId])) {
                return $form['fields'][$fieldId]['type'];
            }
        }

        return '';
    }

    /**
     * Convert one tournament (or every tournament) in the database: migrateRows() written to field_config.
     *
     * A pair of different types gets a Fill from with no question: flagged in the editor ("Fill broken"), shown once in
     * the installer or import messages, and skipped on the next run.
     *
     * @return array{set: int, mismatch: string[]} questions converted; a line per pair of different types
     */
    public static function migrateDatabase(DatabaseInterface $db, ?int $tournamentId = null): array
    {
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'parent_form_id', 'relationship_type', 'title']))
            ->from($db->quoteName('#__regforms_form_definitions'));
        if ($tournamentId !== null) {
            $query->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId);
        }
        $forms = $titles = [];
        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $form) {
            $forms[(int) $form->id] = ['parent' => (int) $form->parent_form_id, 'relationship' => (string) $form->relationship_type, 'fields' => []];
            $titles[(int) $form->id] = (string) $form->title;
        }
        if (!$forms) {
            return ['set' => 0, 'mismatch' => []];
        }
        $rows = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'form_definition_id', 'name', 'label', 'field_type', 'field_config']))
            ->from($db->quoteName('#__regforms_form_fields'))
            ->whereIn($db->quoteName('form_definition_id'), array_keys($forms))
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadObjectList() ?: [] as $f) {
            $forms[(int) $f->form_definition_id]['fields'][(int) $f->id] = ['code' => (string) $f->name, 'type' => (string) $f->field_type,
                'hasFill' => self::of($f->field_config) !== null];
            $rows[(int) $f->id] = $f;
        }

        $result = self::migrateRows($forms);
        foreach ($result['mismatch'] as $pair) {
            $result['set'][$pair['field']] = 0;
        }
        foreach ($result['set'] as $id => $source) {
            $config = json_decode((string) $rows[$id]->field_config, true);
            $config = is_array($config) ? $config : [];
            $config['fillFrom'] = ['fieldId' => $source, 'mode' => 'start'];
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_form_fields'))
                ->set($db->quoteName('field_config') . ' = ' . $db->quote(json_encode($config)))
                ->where($db->quoteName('id') . ' = ' . (int) $id))->execute();
        }
        $lines = [];
        foreach ($result['mismatch'] as $pair) {
            [$q, $s] = [$rows[$pair['field']], $rows[$pair['source']]];
            $lines[] = '"' . $q->label . '" (' . $titles[(int) $q->form_definition_id] . ') was filled from "' . $s->label . '" ('
                . $titles[(int) $s->form_definition_id] . ') by its code; they are different types, so it no longer is. '
                . 'Its Prefill is kept, flagged: choose a question of the same type in the question editor, or remove it.';
        }

        return ['set' => count($result['set']) - count($lines), 'mismatch' => $lines];
    }
}
