<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * The multi-column question (plan Phase 13b, N48): a dropdown whose choices are rows of several columns
 * (School Name — Team Number — Main/Alternate). Joomla-free; its browser twin is media/js/multi-column.js, held
 * to the same cases (tests/Unit/multi-column-cases.json). Rules: tech_docs/DATABASE.md ("Multi-column question").
 *
 * The question's table lives in field_config.table:
 *   {"columns": [{"id": 1, "label": "School Name", "code": "school-name"}, ...], "key": 2, "nextId": 4,
 *    "rows": [{"1": "Oakbrook Second", "2": "30", "3": "Alternate"}, ...]}
 * Columns have a stable numeric id (labels and codes may change; nothing stored points at them), one is the key
 * (its values are unique: team-keyed features read it), and a row is its cells by column id.
 *
 * The stored answer is the whole chosen row as JSON by column id, in column order. It is matched to the table by the
 * key column's value, so a school renamed in the table shows renamed on every entry; a row deleted from the table
 * leaves the entry showing the row it was answered with (flagged in the admin). A stored answer that is not JSON
 * (a Dropdown question changed to this type) is read as a key.
 */
final class MultiColumn
{
    public const TYPE = 'MULTI_COLUMN';
    public const SEPARATOR = " \u{2014} ";
    public const MAX_COLUMNS = 10;
    public const MAX_ROWS = 5000;
    public const MAX_CELL = 255;

    /**
     * The table of a question, normalised from its field_config (JSON or decoded). Never throws: junk is dropped
     * (problems() reports what an editor or import must not store).
     *
     * @return array{columns: array<int, array{id: int, label: string, code: string}>, key: int, nextId: int, rows: array<int, array<int, string>>}
     */
    public static function table(array|string|null $config): array
    {
        $config = is_string($config) ? json_decode($config, true) : $config;
        $raw = is_array($config) && is_array($config['table'] ?? null) ? $config['table'] : [];
        $columns = [];
        foreach (is_array($raw['columns'] ?? null) ? $raw['columns'] : [] as $c) {
            if (!is_array($c)) {
                continue;
            }
            $columns[] = ['id' => (int) ($c['id'] ?? 0), 'label' => trim((string) ($c['label'] ?? '')), 'code' => trim((string) ($c['code'] ?? ''))];
        }
        $rows = [];
        foreach (is_array($raw['rows'] ?? null) ? $raw['rows'] : [] as $r) {
            $cells = [];
            foreach ($columns as $c) {
                $v = is_array($r) ? ($r[$c['id']] ?? $r[(string) $c['id']] ?? '') : '';
                $cells[$c['id']] = is_scalar($v) ? trim((string) $v) : '';
            }
            $rows[] = $cells;
        }
        $nextId = (int) ($raw['nextId'] ?? 0);

        return ['columns' => $columns, 'key' => (int) ($raw['key'] ?? 0), 'rows' => $rows,
            'nextId' => max($nextId, $columns ? max(array_column($columns, 'id')) + 1 : 1)];
    }

    /** The table as field_config.table stores it: rows with no cell filled are dropped (the JS twin does the same). */
    public static function toConfig(array $table): array
    {
        $rows = [];
        foreach ($table['rows'] as $row) {
            if (!self::isBlank($row)) {
                $rows[] = $row;
            }
        }

        return ['columns' => $table['columns'], 'key' => $table['key'], 'nextId' => $table['nextId'], 'rows' => $rows];
    }

    /**
     * Why a table may not be stored, in the editor's words (the JS twin returns the same strings): [string, ...].
     */
    public static function problems(array $table): array
    {
        $out = [];
        $columns = $table['columns'] ?? [];
        if (!$columns) {
            return ['Add at least one column.'];
        }
        if (count($columns) > self::MAX_COLUMNS) {
            $out[] = 'A question can have at most ' . self::MAX_COLUMNS . ' columns.';
        }
        $ids = [];
        $codes = [];
        $label = fn (array $c) => $c['label'] !== '' ? $c['label'] : '(no label)';
        if (array_filter($columns, fn ($c) => $c['label'] === '')) {
            $out[] = 'Every column needs a label.';
        }
        foreach ($columns as $c) {
            if ($c['id'] < 1 || isset($ids[$c['id']])) {
                $out[] = 'Column "' . $label($c) . '" has a missing or repeated id; reload the editor.';
            }
            $ids[$c['id']] = true;
            if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $c['code'])) {
                $out[] = 'Column "' . $label($c) . '" needs a code: lowercase letters, numbers and hyphens.';
            } else {
                $codes[$c['code']] = ($codes[$c['code']] ?? 0) + 1;
            }
        }
        foreach ($codes as $code => $count) {
            if ($count > 1) {
                $out[] = 'The column code "' . $code . '" is used by more than one column.';
            }
        }
        $key = self::column($table, (int) ($table['key'] ?? 0));
        if ($key === null) {
            $out[] = 'Choose the key column.';
        }
        $rows = $table['rows'] ?? [];
        if (count($rows) > self::MAX_ROWS) {
            $out[] = 'A question can have at most ' . self::MAX_ROWS . ' rows.';
        }
        // A cell: one line, not longer than a column can hold (the first offender is named)
        foreach ($rows as $n => $row) {
            foreach ($columns as $c) {
                $cell = (string) ($row[$c['id']] ?? '');
                if (mb_strlen($cell) > self::MAX_CELL) {
                    $out[] = 'Row ' . ($n + 1) . ', column "' . $label($c) . '" is longer than ' . self::MAX_CELL . ' characters.';
                    break 2;
                }
                if (preg_match('/[\x00-\x1f\x7f]/', $cell)) {
                    $out[] = 'Row ' . ($n + 1) . ', column "' . $label($c) . '" contains a line break or tab.';
                    break 2;
                }
            }
        }
        if ($key !== null) {
            $out = array_merge($out, self::keyProblems($table, $key));
        }

        return $out;
    }

    /** A row with no cell filled in (the editor's empty line): not stored, and not checked. */
    private static function isBlank(array $row): bool
    {
        return !array_filter($row, fn ($cell) => trim((string) $cell) !== '');
    }

    /** Blank and repeated values of the key column. */
    private static function keyProblems(array $table, array $key): array
    {
        $out = [];
        $blank = [];
        $seen = [];
        foreach ($table['rows'] as $n => $row) {
            if (self::isBlank($row)) {
                continue;   // dropped when stored
            }
            $value = trim((string) ($row[$key['id']] ?? ''));
            if ($value === '') {
                $blank[] = $n + 1;
                continue;
            }
            $seen[self::compareKey($value)][] = $n + 1;
        }
        if ($blank) {
            $out[] = (count($blank) === 1 ? 'Row ' . $blank[0] . ' has' : 'Rows ' . self::numbers($blank) . ' have')
                . ' no value in the key column "' . $key['label'] . '".';
        }
        $repeated = array_filter($seen, fn ($rows) => count($rows) > 1);
        $shown = 0;
        foreach ($repeated as $rows) {
            if ($shown++ === 5) {
                $out[] = 'And ' . (count($repeated) - 5) . ' more repeated values in the key column "' . $key['label'] . '".';
                break;
            }
            $value = trim((string) ($table['rows'][$rows[0] - 1][$key['id']] ?? ''));
            $out[] = 'The key column "' . $key['label'] . '" must be unique: "' . $value . '" is in rows ' . self::numbers($rows) . '.';
        }

        return $out;
    }

    /** "3", "3 and 7", "3, 7 and 9", "3, 7, 9, 12, 15, …" (at most five named) */
    private static function numbers(array $numbers): string
    {
        if (count($numbers) > 5) {
            return implode(', ', array_slice($numbers, 0, 5)) . ', …';
        }
        $last = array_pop($numbers);

        return $numbers ? implode(', ', $numbers) . ' and ' . $last : (string) $last;
    }

    /** Key values are unique ignoring case and surrounding spaces ("Oak" and "oak " are one row to a person). */
    private static function compareKey(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    /** The column with this id, or null. */
    public static function column(array $table, int $id): ?array
    {
        foreach ($table['columns'] ?? [] as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }

        return null;
    }

    /** The columns whose code changes between two versions of a table (same id, new code): old code => new code. */
    public static function columnRenames(array $before, array $after): array
    {
        $out = [];
        foreach ($before['columns'] ?? [] as $c) {
            $now = self::column($after, $c['id']);
            if ($now !== null && $now['code'] !== $c['code']) {
                $out[$c['code']] = $now['code'];
            }
        }

        return $out;
    }

    /** The column with this code, or null. */
    public static function columnByCode(array $table, string $code): ?array
    {
        foreach ($table['columns'] ?? [] as $c) {
            if ($c['code'] === $code) {
                return $c;
            }
        }

        return null;
    }

    /**
     * One cell of a stored answer, by column id: the table's current row for its key, else the cells it was stored
     * with ('' when the answer is empty or the column has no cell).
     */
    public static function cell(array $table, string $stored, int $columnId): string
    {
        if (trim($stored) === '') {
            return '';
        }
        $r = self::resolve($table, $stored);
        if ($r['row'] === null) {
            return $columnId === (int) ($table['key'] ?? 0) ? $r['key'] : '';
        }

        return trim((string) ($r['row'][$columnId] ?? ''));
    }

    /** A column's distinct non-empty values in table order: the values a show rule on that column can test (13b step 5). */
    public static function columnValues(array $table, int $columnId): array
    {
        $out = [];
        foreach ($table['rows'] ?? [] as $row) {
            $v = trim((string) ($row[$columnId] ?? ''));
            if ($v !== '' && !in_array($v, $out, true)) {
                $out[] = $v;
            }
        }

        return $out;
    }

    /** The table cut down to the key column and $columnIds (what the page needs to resolve a show rule's column). */
    public static function only(array $table, array $columnIds): array
    {
        $keep = array_unique(array_merge([(int) ($table['key'] ?? 0)], array_map('intval', $columnIds)));
        $columns = array_values(array_filter($table['columns'] ?? [], fn ($c) => in_array($c['id'], $keep, true)));
        $ids = array_column($columns, 'id');

        return ['columns' => $columns, 'key' => (int) ($table['key'] ?? 0),
            'rows' => array_map(fn ($row) => array_intersect_key($row, array_flip($ids)), $table['rows'] ?? [])];
    }

    /** The key column's values, in table order (the choices as other features know them). */
    public static function keys(array $table): array
    {
        $out = [];
        foreach ($table['rows'] ?? [] as $row) {
            $out[] = trim((string) ($row[(int) ($table['key'] ?? 0)] ?? ''));
        }

        return array_values(array_filter($out, fn ($k) => $k !== ''));
    }

    /** The row whose key column holds $key (exact, trimmed), or null. */
    public static function rowByKey(array $table, string $key): ?array
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        foreach ($table['rows'] ?? [] as $row) {
            if (trim((string) ($row[(int) ($table['key'] ?? 0)] ?? '')) === $key) {
                return $row;
            }
        }

        return null;
    }

    /** A row as people read it: its non-empty cells in column order, "School — 30 — Alternate". */
    public static function shown(array $table, array $row): string
    {
        $parts = [];
        foreach ($table['columns'] ?? [] as $c) {
            $cell = trim((string) ($row[$c['id']] ?? ''));
            if ($cell !== '') {
                $parts[] = $cell;
            }
        }

        return implode(self::SEPARATOR, $parts);
    }

    /** The stored form of a row: its cells by column id, in column order, canonical JSON. */
    public static function stored(array $table, array $row): string
    {
        $cells = [];
        foreach ($table['columns'] ?? [] as $c) {
            $cells[(string) $c['id']] = trim((string) ($row[$c['id']] ?? ''));
        }

        return json_encode($cells, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR);
    }

    /** A stored answer's cells by column id, or null when it is not a stored row (plain text, empty). */
    public static function cells(string $stored): ?array
    {
        $stored = trim($stored);
        if ($stored === '' || $stored[0] !== '{') {
            return null;
        }
        $decoded = json_decode($stored, true);
        if (!is_array($decoded) || !$decoded) {
            return null;
        }
        $cells = [];
        foreach ($decoded as $id => $cell) {
            $cells[(int) $id] = is_scalar($cell) ? trim((string) $cell) : '';
        }

        return $cells;
    }

    /**
     * What a stored answer is: ['key' => the key text ('' = none), 'row' => the row it shows (the table's row for that
     * key; else the stored cells), 'known' => whether the table has a row with that key].
     *
     * @return array{key: string, row: ?array<int, string>, known: bool}
     */
    public static function resolve(array $table, string $stored): array
    {
        $cells = self::cells($stored);
        $key = $cells !== null ? ($cells[(int) ($table['key'] ?? 0)] ?? '') : trim($stored);
        if ($key === '') {
            return ['key' => '', 'row' => $cells, 'known' => false];
        }
        $row = self::rowByKey($table, $key);

        return ['key' => $key, 'row' => $row ?? $cells, 'known' => $row !== null];
    }

    /** The key text of a stored answer: '' when it has none. */
    public static function keyOf(array $table, string $stored): string
    {
        return self::resolve($table, $stored)['key'];
    }

    /** A stored answer as shown ("School — 30 — Alternate"); an answer that is only a key, or a row, shows as it can. */
    public static function text(array $table, string $stored): string
    {
        if (trim($stored) === '') {
            return '';
        }
        $r = self::resolve($table, $stored);

        return $r['row'] !== null ? self::shown($table, $r['row']) : ($r['key'] !== '' ? $r['key'] : trim($stored));
    }

    /**
     * An answer as the browser sends it (the key) -> its stored form, or null when the table has no such row. A stored
     * row is accepted too (an import, an edit that sends back what it read), matched by its key.
     */
    public static function answerToStored(array $table, string $answer): ?string
    {
        $row = self::rowByKey($table, self::keyOf($table, $answer));

        return $row === null ? null : self::stored($table, $row);
    }

    /**
     * Keep the stored row of an answer whose key did not change: an edit that only re-sends the key must not count
     * as a change when the table's other cells were edited meanwhile. @return string the value to store
     */
    public static function keepStored(array $table, string $new, ?string $stored): string
    {
        if ($stored !== null && trim($stored) !== '' && $new !== '' && self::keyOf($table, $stored) === self::keyOf($table, $new)
            && self::cells($stored) !== null) {
            return $stored;
        }

        return $new;
    }

    /** The answer a cell of the key column makes: the table's rows as [key, shown] choices for the public page. */
    public static function choices(array $table): array
    {
        $out = [];
        foreach ($table['rows'] ?? [] as $row) {
            $key = trim((string) ($row[(int) ($table['key'] ?? 0)] ?? ''));
            if ($key !== '') {
                $out[] = ['value' => $key, 'text' => self::shown($table, $row)];
            }
        }

        return $out;
    }
}
