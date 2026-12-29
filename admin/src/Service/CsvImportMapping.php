<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

/**
 * Which tournament target each CSV column goes to (Joomla-free). Targets: 'uuid:<form id>', 'parent_uuid:<form id>',
 * 'created:<form id>', 'modified:<form id>', 'field:<question id>', 'field:<question id>.<column id>' (one column of a
 * multi-column question, Phase 13b: the export writes one CSV column per question column), '' = not imported.
 *
 * Auto: by the codes row (form code + question code), else by form title + question label (unique match only;
 * shown as "matched by label" for the admin to check). Display only and Write back questions are never targets:
 * their answer is the earlier question's, imported from that question's own column (Phase 6 decision 9).
 *
 * Catalog (CsvImport::catalog()): list of forms in export order,
 *   ['id', 'code', 'title', 'parent' => parent form id or 0, 'fields' => [['id', 'code', 'label', 'type', 'copy' => null|'display'|'writeback', 'required',
 *    'columns' => [['id', 'code', 'label', 'key'], ...] for a multi-column question], ...]]
 */
final class CsvImportMapping
{
    public const BY_CODE = 'code';
    public const BY_LABEL = 'label';
    public const CHOSEN = 'chosen';

    /** Labels of the export's metadata columns (labels row) => kind. */
    private const META_LABELS = ['uuid' => 'uuid', 'parentuuid' => 'parent_uuid', 'created' => 'created', 'modified' => 'modified'];

    /**
     * @return array<int, array{target: string, how: ?string, note: ?string}> column index => mapping
     */
    public static function auto(array $columns, array $catalog): array
    {
        $formByCode = [];
        $formsByTitle = [];
        $byTitleLabel = [];
        $byLabel = [];
        foreach ($catalog as $form) {
            $formByCode[$form['code']] = $form;
            $formsByTitle[self::norm($form['title'])][] = $form;
            foreach ($form['fields'] as $field) {
                if ($field['copy'] === null) {
                    foreach (self::fieldTargets($field) as [$id, $label]) {
                        $byTitleLabel[self::norm($form['title'])][self::norm($label)][] = $id;
                        $byLabel[self::norm($label)][] = $id;
                    }
                }
            }
        }

        $out = [];
        $taken = [];
        foreach ($columns as $col) {
            $m = ['target' => '', 'how' => null, 'note' => null];
            $form = $col['formCode'] !== null ? ($formByCode[$col['formCode']] ?? null) : null;

            if ($col['kind'] === 'test') {
                $m['note'] = 'Test entry column: not imported (new entries are test entries only in a Draft tournament).';
            } elseif ($form && $col['kind'] === 'field') {
                // "code.column": one column of a multi-column question (codes never hold a dot)
                [$fieldCode, $columnCode] = array_pad(explode('.', (string) $col['fieldCode'], 2), 2, null);
                $field = self::fieldByCode($form, $fieldCode);
                $column = $field && $columnCode !== null ? self::columnByCode($field, $columnCode) : null;
                if ($field && $field['copy'] !== null) {
                    $m['note'] = self::copyNote($field);
                } elseif ($field && $columnCode === null) {
                    $m = ['target' => 'field:' . $field['id'], 'how' => self::BY_CODE, 'note' => null];
                } elseif ($column !== null) {
                    $m = ['target' => 'field:' . $field['id'] . '.' . $column['id'], 'how' => self::BY_CODE, 'note' => null];
                }
            } elseif ($form && $col['kind'] !== null && ($col['kind'] !== 'parent_uuid' || $form['parent'])) {
                $m = ['target' => $col['kind'] . ':' . $form['id'], 'how' => self::BY_CODE, 'note' => null];
            }

            if ($m['target'] === '' && $m['note'] === null) {
                $m = self::byLabel($col, $formsByTitle, $byTitleLabel, $byLabel, $catalog) ?? $m;
            }
            if ($m['target'] !== '' && isset($taken[$m['target']])) {
                $m = ['target' => '', 'how' => null, 'note' => 'Column ' . self::letter($taken[$m['target']]) . ' already goes there.'];
            }
            if ($m['target'] !== '') {
                $taken[$m['target']] = $col['index'];
            }
            $out[$col['index']] = $m;
        }

        return $out;
    }

    /**
     * The admin's choices from the map screen (column index => target); a choice equal to the automatic one keeps
     * its "how". Unknown or not allowed targets are refused.
     *
     * @throws \InvalidArgumentException
     */
    public static function chosen(array $columns, array $catalog, array $choices): array
    {
        $auto = self::auto($columns, $catalog);
        $allowed = array_flip(array_column(self::targets($catalog), 'value'));
        $out = [];
        foreach ($columns as $col) {
            $i = $col['index'];
            $target = (string) ($choices[$i] ?? '');
            if ($target !== '' && !isset($allowed[$target])) {
                throw new \InvalidArgumentException('Column ' . self::letter($i) . ': that target is not part of this tournament.');
            }
            $out[$i] = $target === $auto[$i]['target'] ? $auto[$i]
                : ['target' => $target, 'how' => $target === '' ? null : self::CHOSEN, 'note' => null];
        }

        return $out;
    }

    /**
     * Every target the map screen offers, grouped by form: [['group' => form title, 'value', 'label'], ...].
     * Display only and Write back questions are left out.
     */
    public static function targets(array $catalog): array
    {
        $out = [];
        foreach ($catalog as $form) {
            $add = function (string $value, string $label) use (&$out, $form) {
                $out[] = ['group' => $form['title'], 'value' => $value, 'label' => $label];
            };
            $add('uuid:' . $form['id'], 'UUID');
            if ($form['parent']) {
                $add('parent_uuid:' . $form['id'], 'Parent UUID');
            }
            $add('created:' . $form['id'], 'Created');
            $add('modified:' . $form['id'], 'Modified');
            foreach ($form['fields'] as $field) {
                if ($field['copy'] === null) {
                    foreach (self::fieldTargets($field) as [$id, $label]) {
                        $add('field:' . $id, $label);
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The targets of a question: [id, label] — the question itself; a multi-column question also each of its columns
     * ("Team — School Name"), the way the export writes them.
     */
    private static function fieldTargets(array $field): array
    {
        $out = [[(string) $field['id'], $field['label']]];
        foreach ($field['columns'] ?? [] as $c) {
            $out[] = [$field['id'] . '.' . $c['id'], $field['label'] . ' — ' . $c['label']];
        }

        return $out;
    }

    private static function columnByCode(array $field, string $code): ?array
    {
        foreach ($field['columns'] ?? [] as $c) {
            if ($c['code'] === $code) {
                return $c;
            }
        }

        return null;
    }

    /**
     * What stops the import whatever the rows hold: two columns to one target; a form with answer or timestamp
     * columns but no UUID column (its entries cannot be identified); a sub-form or linked form whose parent
     * cannot be found (no Parent UUID column and no UUID column of the parent form); nothing to import.
     *
     * @return string[]
     */
    public static function problems(array $mapping, array $catalog): array
    {
        $problems = [];
        $seen = [];
        $forms = [];
        foreach ($catalog as $form) {
            $forms[$form['id']] = $form;
        }
        $formOf = self::formOfTarget($catalog);
        $used = [];   // form id => [kind => true]
        foreach ($mapping as $i => $m) {
            if ($m['target'] === '') {
                continue;
            }
            if (isset($seen[$m['target']])) {
                $problems[] = 'Columns ' . self::letter($seen[$m['target']]) . ' and ' . self::letter($i) . ' go to the same target.';
            }
            $seen[$m['target']] = $i;
            [$kind] = explode(':', $m['target']);
            $used[$formOf[$m['target']]][$kind] = true;
        }
        if (!$seen) {
            return ['No column goes to this tournament: check the mapping.'];
        }
        // A multi-column question takes its answer from one place: its whole-answer column or its key column
        $byQuestion = [];
        foreach ($seen as $target => $i) {
            if (str_starts_with($target, 'field:')) {
                [$q, $c] = array_pad(explode('.', substr($target, 6), 2), 2, null);
                if ($c === null) {
                    $byQuestion[$q]['whole'] = $i;
                } else {
                    $byQuestion[$q]['columns'][$c] = $i;
                }
            }
        }
        foreach ($catalog as $form) {
            foreach ($form['fields'] as $field) {
                $mine = $byQuestion[(string) $field['id']] ?? null;
                if (!$mine || empty($field['columns'])) {
                    continue;
                }
                $key = array_values(array_filter($field['columns'], fn ($c) => $c['key']))[0] ?? null;
                if (isset($mine['whole'], $mine['columns'])) {
                    $problems[] = 'Columns ' . self::letter($mine['whole']) . ' and ' . self::letter(reset($mine['columns'])) . ' both hold "' . $field['label'] . '": map one of them.';
                } elseif (isset($mine['columns']) && $key !== null && !isset($mine['columns'][(string) $key['id']])) {
                    $problems[] = '"' . $field['label'] . '": map its key column "' . $field['label'] . ' — ' . $key['label'] . '"; the other columns are read from the question\'s table.';
                }
            }
        }
        foreach ($used as $formId => $kinds) {
            $form = $forms[$formId];
            if (!isset($kinds['uuid'])) {
                $problems[] = '"' . $form['title'] . '" has columns but no UUID column, so its entries cannot be identified. '
                    . 'Export with "Include import metadata", or map its UUID column.';
            } elseif ($form['parent'] && !isset($kinds['parent_uuid']) && !isset($used[$form['parent']]['uuid'])) {
                $problems[] = '"' . $form['title'] . '" has no Parent UUID column, and its parent form "' . $forms[$form['parent']]['title']
                    . '" has no UUID column: its entries cannot be placed.';
            }
        }

        return $problems;
    }

    /** target => form id */
    public static function formOfTarget(array $catalog): array
    {
        $out = [];
        foreach ($catalog as $form) {
            foreach (['uuid', 'parent_uuid', 'created', 'modified'] as $kind) {
                $out[$kind . ':' . $form['id']] = $form['id'];
            }
            foreach ($form['fields'] as $field) {
                foreach (self::fieldTargets($field) as [$id]) {
                    $out['field:' . $id] = $form['id'];
                }
            }
        }

        return $out;
    }

    /** Spreadsheet column name of a 0-based index: 0 => A, 26 => AA. */
    public static function letter(int $index): string
    {
        $s = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }

        return $s;
    }

    private static function byLabel(array $col, array $formsByTitle, array $byTitleLabel, array $byLabel, array $catalog): ?array
    {
        $title = self::norm($col['formTitle']);
        $label = self::norm($col['label']);
        if ($label === '') {
            return null;
        }
        if (isset(self::META_LABELS[$label])) {
            $forms = $formsByTitle[$title] ?? [];
            $kind = self::META_LABELS[$label];
            if (count($forms) === 1 && ($kind !== 'parent_uuid' || $forms[0]['parent'])) {
                return ['target' => $kind . ':' . $forms[0]['id'], 'how' => self::BY_LABEL, 'note' => null];
            }

            return null;
        }
        $ids = $title !== '' ? ($byTitleLabel[$title][$label] ?? []) : ($byLabel[$label] ?? []);

        return count($ids) === 1 ? ['target' => 'field:' . $ids[0], 'how' => self::BY_LABEL, 'note' => null] : null;
    }

    private static function fieldByCode(array $form, string $code): ?array
    {
        foreach ($form['fields'] as $field) {
            if ($field['code'] === $code) {
                return $field;
            }
        }

        return null;
    }

    private static function copyNote(array $field): string
    {
        $mode = $field['copy'] === 'display' ? 'Display only' : 'Write back';

        return $mode . ' question: its answer belongs to the earlier question and is imported from that question\'s column.';
    }

    /** Case, spacing and punctuation do not matter when matching by label. */
    private static function norm(string $s): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($s))) ?? '';
    }
}
