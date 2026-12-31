<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;
use Joomla\CMS\Language\Text;

/**
 * Reads a CSV export for the import (Joomla-free apart from its messages, Text): the codes row when the export had import metadata, the
 * form titles and question labels rows, then the data rows. Row numbers are the spreadsheet's (1 = first row).
 * Format: tech_docs/ADMIN.md "CSV export" / "CSV import".
 */
final class CsvImportFile
{
    public const MAX_BYTES = 4 * 1024 * 1024;

    /** Codes the export writes: uuid:<form>, parent_uuid:<form>, created:<form>, modified:<form>, field:<form>:<question>
     * (field:<form>:<question>.<column> for each column of a multi-column question), test. */
    private const CODE = '/^(?:(uuid|parent_uuid|created|modified):([^:]+)|(field):([^:]+):(.+)|(test))$/';

    /**
     * @return array{
     *   columns: list<array{index: int, code: ?string, kind: ?string, formCode: ?string, fieldCode: ?string, formTitle: string, label: string}>,
     *   rows: list<array{row: int, cells: list<string>}>,
     *   hasCodes: bool
     * }
     * @throws \InvalidArgumentException with a message for the admin when the file cannot be read
     */
    public static function parse(string $text): array
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (trim($text) === '') {
            throw new \InvalidArgumentException(Text::_('COM_REGFORMS_CSV_FILE_EMPTY'));
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException(Text::_('COM_REGFORMS_CSV_FILE_NOT_UTF8'));
        }

        $records = [];
        $h = fopen('php://temp', 'r+');
        fwrite($h, $text);
        rewind($h);
        while (($r = fgetcsv($h, null, ',', '"', '')) !== false) {
            $records[] = array_map(fn ($c) => (string) $c, $r);
        }
        fclose($h);

        $hasCodes = false;
        foreach ($records[0] as $cell) {
            if (preg_match(self::CODE, CsvCells::unguard($cell))) {
                $hasCodes = true;
                break;
            }
        }
        $header = $hasCodes ? 3 : 2;
        if (count($records) < $header) {
            throw new \InvalidArgumentException(Text::_('COM_REGFORMS_CSV_FILE_NO_HEADER'));
        }
        [$codes, $titles, $labels] = $hasCodes ? [$records[0], $records[1], $records[2]] : [[], $records[0], $records[1]];

        $width = max(count($codes), count($titles), count($labels));
        $columns = [];
        $title = '';
        for ($i = 0; $i < $width; $i++) {
            // The export writes a form's title over the first column of its block only
            $t = trim(CsvCells::unguard($titles[$i] ?? ''));
            if ($t !== '') {
                $title = $t;
            }
            $code = CsvCells::unguard(trim($codes[$i] ?? ''));
            $m = [];
            $matched = $code !== '' && preg_match(self::CODE, $code, $m);
            $columns[] = [
                'index' => $i,
                'code' => $code !== '' ? $code : null,
                'kind' => $matched ? ($m[1] ?: ($m[3] ?? '') ?: ($m[6] ?? '')) : null,
                'formCode' => $matched ? (($m[2] ?? '') ?: ($m[4] ?? '') ?: null) : null,
                'fieldCode' => $matched && ($m[5] ?? '') !== '' ? $m[5] : null,
                'formTitle' => $title,
                'label' => trim(CsvCells::unguard($labels[$i] ?? '')),
            ];
        }

        $rows = [];
        foreach (array_slice($records, $header, null, true) as $n => $cells) {
            if (implode('', array_map('trim', $cells)) === '') {
                continue;   // blank line
            }
            $extra = array_filter(array_slice($cells, $width), fn ($c) => trim($c) !== '');
            if ($extra) {
                throw new \InvalidArgumentException(Text::sprintf('COM_REGFORMS_CSV_FILE_WIDE_ROW', $n + 1));
            }
            $rows[] = ['row' => $n + 1, 'cells' => array_map(
                fn ($i) => CsvCells::unguard($cells[$i] ?? ''),
                range(0, $width - 1)
            )];
        }

        return ['columns' => $columns, 'rows' => $rows, 'hasCodes' => $hasCodes];
    }
}
