<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

/**
 * The CSV export's formula guard and its exact inverse for the CSV import.
 */
final class CsvCells
{
    /**
     * Neutralise spreadsheet formulas: a cell starting with = @ tab or CR, or with + / - followed by
     * anything other than a plain number or phone number, is prefixed with an apostrophe so
     * Excel/Sheets show it as text instead of evaluating submitted data. Leading apostrophes are looked
     * past, so a typed "'=x" becomes "''=x" and unguard() can tell it from a guarded "=x".
     */
    public static function guard(mixed $value): string
    {
        $value = (string) $value;
        $text = ltrim($value, "'");
        if ($text === '') {
            return $value;
        }

        $first = $text[0];
        if (in_array($first, ['=', '@', "\t", "\r"], true)
            || (in_array($first, ['+', '-'], true) && !preg_match('/^[+-][\d\s().-]*$/', $text))) {
            return "'" . $value;
        }

        return $value;
    }

    /** Undo guard(): the apostrophe goes only where guard() would have added it (one a family typed stays). */
    public static function unguard(string $cell): string
    {
        return $cell !== '' && $cell[0] === "'" && self::guard(substr($cell, 1)) === $cell ? substr($cell, 1) : $cell;
    }
}
