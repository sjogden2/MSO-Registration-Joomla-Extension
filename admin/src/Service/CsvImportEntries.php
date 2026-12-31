<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\SubmissionValidator;

/**
 * The entries a mapped CSV describes (Joomla-free apart from its messages, Text). The export repeats an entry on every row below it (a team on
 * each of its students' rows), so an entry is collected once per form + UUID; rows that disagree about it stop
 * the import. A sub-form or linked entry's parent is its Parent UUID cell, else the parent form's UUID on the row.
 * A multi-column question mapped by its columns (Phase 13b) is answered by its key column's cell: the server stores the
 * table's row for that key; the other cells are the table's and are not read.
 */
final class CsvImportEntries
{
    /**
     * @param array $rows    CsvImportFile::parse()['rows']
     * @param array $mapping column index => ['target' => ...] (CsvImportMapping)
     * @param array $catalog CsvImportMapping catalog
     * @return array{entries: list<array{form: int, uuid: string, row: int, parent: ?string, created: ?string, modified: ?string, values: array<int, string>}>, problems: string[]}
     */
    public static function build(array $rows, array $mapping, array $catalog): array
    {
        $forms = [];
        $depth = [];
        foreach ($catalog as $form) {
            $forms[$form['id']] = $form;
            $depth[$form['id']] = $form['parent'] ? $depth[$form['parent']] + 1 : 0;
        }
        $labels = [];
        foreach ($catalog as $form) {
            foreach ($form['fields'] as $field) {
                $labels[$field['id']] = $field['label'];
            }
        }

        // The key column of each multi-column question
        $keyOf = [];
        foreach ($catalog as $form) {
            foreach ($form['fields'] as $field) {
                foreach ($field['columns'] ?? [] as $c) {
                    if ($c['key']) {
                        $keyOf[$field['id']] = (int) $c['id'];
                    }
                }
            }
        }

        // form id => kind => column index; questions: form id => [field id => column index]
        $cols = [];
        foreach ($mapping as $i => $m) {
            if ($m['target'] === '') {
                continue;
            }
            [$kind, $id] = explode(':', $m['target']);
            if ($kind === 'field') {
                $formId = CsvImportMapping::formOfTarget($catalog)[$m['target']];
                [$fieldId, $column] = array_pad(explode('.', $id, 2), 2, null);
                if ($column === null) {
                    $cols[$formId]['fields'][(int) $fieldId] = $i;
                } elseif (($keyOf[(int) $fieldId] ?? null) === (int) $column) {
                    $cols[$formId]['fields'][(int) $fieldId] = $i;   // the key column answers the question
                }
            } else {
                $cols[(int) $id][$kind] = $i;
            }
        }

        $entries = [];
        $problems = [];
        foreach ($rows as $r) {
            $cells = $r['cells'];
            $at = fn (?int $i) => $i === null ? null : trim($cells[$i] ?? '');
            foreach ($catalog as $form) {
                $c = $cols[$form['id']] ?? null;
                if (!isset($c['uuid'])) {
                    continue;
                }
                $name = $form['title'];
                $uuid = $at($c['uuid']);
                $values = [];
                foreach ($c['fields'] ?? [] as $fieldId => $i) {
                    $values[$fieldId] = $cells[$i] ?? '';
                }
                $meta = ['created' => $at($c['created'] ?? null), 'modified' => $at($c['modified'] ?? null)];

                if ($uuid === '') {
                    if (implode('', array_map('trim', $values)) . implode('', $meta) . ($at($c['parent_uuid'] ?? null) ?? '') !== '') {
                        $problems[] = Text::sprintf('COM_REGFORMS_CSV_ROW_NO_UUID', $r['row'], $name);
                    }
                    continue;
                }
                if (!SubmissionValidator::isUuid($uuid)) {
                    $problems[] = Text::sprintf('COM_REGFORMS_CSV_ROW_BAD_UUID', $r['row'], $uuid, $name);
                    continue;
                }

                $parent = null;
                if ($form['parent']) {
                    $own = $at($c['parent_uuid'] ?? null);
                    $onRow = isset($cols[$form['parent']]['uuid']) ? $at($cols[$form['parent']]['uuid']) : null;
                    if ($own !== null && $own !== '' && $onRow !== null && $onRow !== '' && $own !== $onRow) {
                        $problems[] = Text::sprintf('COM_REGFORMS_CSV_ROW_PARENT_MISMATCH', $r['row'], $name, $forms[$form['parent']]['title']);
                        continue;
                    }
                    $parent = ($own ?? '') !== '' ? $own : (($onRow ?? '') !== '' ? $onRow : null);
                    if ($parent === null) {
                        $problems[] = Text::sprintf('COM_REGFORMS_CSV_ROW_NO_PARENT', $r['row'], $name, $uuid);
                        continue;
                    }
                    if (!SubmissionValidator::isUuid($parent)) {
                        $problems[] = Text::sprintf('COM_REGFORMS_CSV_ROW_BAD_PARENT', $r['row'], $parent, $name);
                        continue;
                    }
                }

                $key = $form['id'] . '|' . $uuid;
                if (!isset($entries[$key])) {
                    $entries[$key] = ['form' => $form['id'], 'uuid' => $uuid, 'row' => $r['row'], 'parent' => $parent]
                        + $meta + ['values' => $values];
                    continue;
                }
                // The same entry on another row (ancestors repeat on every row below them): it must agree
                $first = $entries[$key];
                $differs = [];
                foreach ($values as $fieldId => $v) {
                    if ($v !== $first['values'][$fieldId]) {
                        $differs[] = '“' . $labels[$fieldId] . '”';
                    }
                }
                foreach (['parent' => 'COM_REGFORMS_CSV_PARENT_UUID', 'created' => 'COM_REGFORMS_CSV_CREATED', 'modified' => 'COM_REGFORMS_CSV_MODIFIED'] as $k => $label) {
                    if (($k === 'parent' ? $parent : $meta[$k]) !== $first[$k]) {
                        $differs[] = Text::_($label);
                    }
                }
                if ($differs) {
                    $problems[] = Text::sprintf('COM_REGFORMS_CSV_ROWS_DIFFER', $first['row'], $r['row'], $name, $uuid, implode(', ', $differs));
                }
            }
        }

        // Parents before their children
        $entries = array_values($entries);
        usort($entries, fn ($a, $b) => [$depth[$a['form']], $a['row']] <=> [$depth[$b['form']], $b['row']]);

        return ['entries' => $entries, 'problems' => array_values(array_unique($problems))];
    }
}
