<?php

use Joomla\Component\Regforms\Administrator\Service\CsvCells;
use Joomla\Component\Regforms\Administrator\Service\CsvImportEntries;
use Joomla\Component\Regforms\Administrator\Service\CsvImportFile;
use Joomla\Component\Regforms\Administrator\Service\CsvImportMapping;
use PHPUnit\Framework\TestCase;

/**
 * CSV import, the Joomla-free parts (admin/src/Service/CsvCells, CsvImportFile, CsvImportMapping, CsvImportEntries).
 * The database pass (CsvImport) is covered by the integration tests [P6 import].
 */
class CsvImportTest extends TestCase
{
    private const T = '11111111-1111-4111-8111-111111111111';
    private const T2 = '22222222-2222-4222-8222-222222222222';
    private const S1 = '33333333-3333-4333-8333-333333333333';
    private const S2 = '44444444-4444-4444-8444-444444444444';

    /** Two forms: Team (root) and Student (sub-form), plus a Write back question on Student. */
    private static function catalog(): array
    {
        return [
            ['id' => 1, 'code' => 'team', 'title' => 'Team', 'parent' => 0, 'relationship' => 'division', 'fields' => [
                ['id' => 10, 'code' => 'name', 'label' => 'Team Name', 'type' => 'TEXT', 'copy' => null, 'required' => true],
                ['id' => 11, 'code' => 'coach', 'label' => 'Coach', 'type' => 'EMAIL', 'copy' => null, 'required' => false],
            ]],
            ['id' => 2, 'code' => 'student', 'title' => 'Student', 'parent' => 1, 'relationship' => 'sub_form', 'fields' => [
                ['id' => 20, 'code' => 'name', 'label' => 'Student Name', 'type' => 'TEXT', 'copy' => null, 'required' => true],
                ['id' => 21, 'code' => 'coach-check', 'label' => 'Coach (check)', 'type' => 'EMAIL', 'copy' => 'writeback', 'required' => false],
            ]],
        ];
    }

    private static function csv(array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        foreach ($rows as $r) {
            fputcsv($h, array_map([CsvCells::class, 'guard'], $r), ',', '"', '');
        }
        rewind($h);

        return stream_get_contents($h);
    }

    /** An export of the catalog with metadata: team T (2 students) and team T2 (none). */
    private static function export(): array
    {
        return [
            ['uuid:team', 'created:team', 'field:team:name', 'field:team:coach', 'uuid:student', 'parent_uuid:student', 'field:student:name', 'field:student:coach-check'],
            ['Team', '', '', '', 'Student', '', '', ''],
            ['UUID', 'Created', 'Team Name', 'Coach', 'UUID', 'Parent UUID', 'Student Name', 'Coach (check)'],
            [self::T, '2026-01-02 03:04:05', '=SUM(1)', 'a@b.org', self::S1, self::T, 'Ann', 'a@b.org'],
            [self::T, '2026-01-02 03:04:05', '=SUM(1)', 'a@b.org', self::S2, self::T, 'Bo', 'a@b.org'],
            [self::T2, '', 'Car', '', '', '', '', ''],
        ];
    }

    public function testTheFormulaGuardRoundTripsEveryValue(): void
    {
        $values = ['', 'plain', '=SUM(1)', '@x', "\tx", '+1 555 0100', '-42', '-x', "'typed", "'=x", "''=x", "'", "'''", '+', 'a=b'];
        foreach ($values as $v) {
            $this->assertSame($v, CsvCells::unguard(CsvCells::guard($v)), 'round trip of ' . json_encode($v));
        }
        $this->assertSame("'=SUM(1)", CsvCells::guard('=SUM(1)'));
        $this->assertSame('+1 555 0100', CsvCells::guard('+1 555 0100'), 'phone numbers stay as they are');
        $this->assertSame("'typed", CsvCells::guard("'typed"), 'a typed apostrophe before plain text stays as it is');
        $this->assertSame("''=x", CsvCells::guard("'=x"), 'a typed apostrophe before a formula is told apart from the guard');
    }

    public function testTheFileIsReadWithItsCodesTitlesAndLabels(): void
    {
        $f = CsvImportFile::parse("\xEF\xBB\xBF" . self::csv(self::export()) . "\n,,,,,,,\n");
        $this->assertTrue($f['hasCodes']);
        $this->assertSame(['index' => 4, 'code' => 'uuid:student', 'kind' => 'uuid', 'formCode' => 'student', 'fieldCode' => null, 'formTitle' => 'Student', 'label' => 'UUID'], $f['columns'][4]);
        $this->assertSame(['field', 'team', 'name', 'Team'], [$f['columns'][2]['kind'], $f['columns'][2]['formCode'], $f['columns'][2]['fieldCode'], $f['columns'][2]['formTitle']], 'title carried over the block');
        $this->assertSame([4, 5, 6], array_column($f['rows'], 'row'), 'spreadsheet row numbers; the blank line is skipped');
        $this->assertSame('=SUM(1)', $f['rows'][0]['cells'][2], 'the formula guard is undone');

        $plain = CsvImportFile::parse(self::csv(array_slice(self::export(), 1)));
        $this->assertFalse($plain['hasCodes']);
        $this->assertSame([null, 'UUID', 'Team'], [$plain['columns'][0]['code'], $plain['columns'][0]['label'], $plain['columns'][0]['formTitle']]);

        $refused = [
            ['', 'The file is empty: choose the CSV file again.'],
            ["a,b\n", 'The file has no header rows'],
            ["\xC0\xFF,x\ny,z\n", 'not UTF-8'],
            [self::csv(array_merge(self::export(), [[self::T, '', 'x', '', '', '', '', '', 'extra']])), 'Row 7 has more cells than the header'],
        ];
        foreach ($refused as [$text, $message]) {
            try {
                CsvImportFile::parse($text);
                $this->fail('accepted: ' . $message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testColumnsAreMatchedByCodeThenByLabel(): void
    {
        $cat = self::catalog();
        $m = CsvImportMapping::auto(CsvImportFile::parse(self::csv(self::export()))['columns'], $cat);
        $this->assertSame(['uuid:1', 'created:1', 'field:10', 'field:11', 'uuid:2', 'parent_uuid:2', 'field:20', ''], array_column($m, 'target'));
        $this->assertSame('code', $m[0]['how']);
        $this->assertStringStartsWith('Write back question', $m[7]['note'], 'a Write back column is never imported');

        $byLabel = CsvImportMapping::auto(CsvImportFile::parse(self::csv(array_slice(self::export(), 1)))['columns'], $cat);
        $this->assertSame(['uuid:1', 'created:1', 'field:10', 'field:11', 'uuid:2', 'parent_uuid:2', 'field:20', ''], array_column($byLabel, 'target'));
        $this->assertSame(['label'], array_values(array_unique(array_filter(array_column($byLabel, 'how')))));

        // Codes from another tournament fall back to labels; a second column for the same target is not imported
        $other = self::export();
        $other[0] = array_map(fn ($c) => str_replace(['team', 'student'], ['team-2025', 'student-2025'], $c), $other[0]);
        $other[2][3] = 'Team Name';
        $m = CsvImportMapping::auto(CsvImportFile::parse(self::csv($other))['columns'], $cat);
        $this->assertSame(['field:10', 'label'], [$m[2]['target'], $m[2]['how']]);
        $this->assertSame(['', 'Column C already goes there.'], [$m[3]['target'], $m[3]['note']]);

        // The admin's choices: the automatic one keeps its "how"; unknown targets are refused
        $cols = CsvImportFile::parse(self::csv(self::export()))['columns'];
        $chosen = CsvImportMapping::chosen($cols, $cat, [0 => 'uuid:1', 1 => 'created:1', 2 => 'field:11', 3 => '']);
        $this->assertSame(['code', 'chosen', null], [$chosen[0]['how'], $chosen[2]['how'], $chosen[3]['how']]);
        $this->expectException(\InvalidArgumentException::class);
        CsvImportMapping::chosen($cols, $cat, [7 => 'field:21']);
    }

    public function testMappingProblemsStopTheImport(): void
    {
        $cat = self::catalog();
        $map = fn (array $targets) => array_map(fn ($t) => ['target' => $t], $targets);
        $this->assertSame([], CsvImportMapping::problems($map(['uuid:1', 'field:10', 'uuid:2', 'field:20']), $cat), 'parent from the Team UUID column');
        $this->assertSame(['No column goes to this tournament: check the mapping.'], CsvImportMapping::problems($map(['', '']), $cat));
        $this->assertSame(['Columns A and B go to the same target: set one of them to Not imported.'], CsvImportMapping::problems($map(['uuid:1', 'uuid:1']), $cat));
        $this->assertStringStartsWith('“Team” has columns but no UUID column', CsvImportMapping::problems($map(['field:10']), $cat)[0]);
        $this->assertStringStartsWith('“Student” has no Parent UUID column, and its parent form “Team” has no UUID column',
            CsvImportMapping::problems($map(['uuid:2', 'field:20']), $cat)[0]);
        $this->assertSame('AA', CsvImportMapping::letter(26));
    }

    public function testRowsBecomeEntriesOncePerUuidParentsFirst(): void
    {
        $cat = self::catalog();
        $build = function (array $export) use ($cat) {
            $f = CsvImportFile::parse(self::csv($export));
            return CsvImportEntries::build($f['rows'], CsvImportMapping::auto($f['columns'], $cat), $cat);
        };
        $b = $build(self::export());
        $this->assertSame([], $b['problems']);
        $this->assertSame([[1, self::T], [1, self::T2], [2, self::S1], [2, self::S2]], array_map(fn ($e) => [$e['form'], $e['uuid']], $b['entries']));
        $this->assertSame(['form' => 1, 'uuid' => self::T, 'row' => 4, 'parent' => null, 'created' => '2026-01-02 03:04:05', 'modified' => null,
            'values' => [10 => '=SUM(1)', 11 => 'a@b.org']], $b['entries'][0]);
        $this->assertSame([self::T, [20 => 'Bo']], [$b['entries'][3]['parent'], $b['entries'][3]['values']], 'Write back column not read');

        // Parent from the Team UUID on the row when the file has no Parent UUID column
        $noParent = array_map(fn ($r) => array_values(array_diff_key($r, [5 => 1])), self::export());
        $this->assertSame(self::T, $build($noParent)['entries'][2]['parent']);

        $bad = self::export();
        $bad[4][2] = 'Changed here only';
        $bad[5][0] = 'not-a-uuid';
        $bad[3][5] = self::T2;
        $this->assertSame([
            'Row 4: the Parent UUID of “Student” is not the “Team” UUID on the same row. Make them the same.',
            'Rows 4 and 5 differ for the “Team” entry ' . self::T . ': “Team Name”. An entry repeats on every row below it; change it the same way on each.',
            'Row 6: “not-a-uuid” in the UUID column of “Team” is not a UUID. Keep the UUIDs as exported.',
        ], $build($bad)['problems']);

        $orphan = self::export();
        $orphan[5][4] = '';
        $orphan[5][6] = 'Answer without entry';
        $this->assertSame(['Row 6: answers for “Student” but no UUID. Fill in its UUID column, or clear its answers.'], $build($orphan)['problems']);
    }

    /** A multi-column question (Phase 13b): mapped by its columns, answered by the key column's cell. */
    public function testAMultiColumnQuestionIsMappedByItsColumnsAndAnsweredByItsKey(): void
    {
        $catalog = [['id' => 1, 'code' => 'team', 'title' => 'Team', 'parent' => 0, 'relationship' => 'division', 'fields' => [
            ['id' => 10, 'code' => 'team', 'label' => 'Team', 'type' => 'MULTI_COLUMN', 'copy' => null, 'required' => true, 'columns' => [
                ['id' => 1, 'code' => 'school', 'label' => 'School', 'key' => false], ['id' => 2, 'code' => 'number', 'label' => 'Team Number', 'key' => true]]],
        ]]];
        $file = CsvImportFile::parse(self::csv([
            ['uuid:team', 'field:team:team.school', 'field:team:team.number'],
            ['Team', '', ''],
            ['UUID', 'Team — School', 'Team — Team Number'],
            [self::T, 'Oakbrook', '30'],
        ]));
        $mapping = CsvImportMapping::auto($file['columns'], $catalog);
        $this->assertSame(['uuid:1', 'field:10.1', 'field:10.2'], array_column($mapping, 'target'));
        $this->assertSame(['code', 'code', 'code'], array_column($mapping, 'how'), 'matched by the codes row');
        $this->assertSame([], CsvImportMapping::problems($mapping, $catalog));
        $entries = CsvImportEntries::build($file['rows'], $mapping, $catalog)['entries'];
        $this->assertSame([10 => '30'], $entries[0]['values'], 'the key column answers');

        // By label (no codes row) the same
        $byLabel = CsvImportFile::parse(self::csv([['Team', '', ''], ['UUID', 'Team — School', 'Team — Team Number'], [self::T, 'Oakbrook', '30']]));
        $this->assertSame(['uuid:1', 'field:10.1', 'field:10.2'], array_column(CsvImportMapping::auto($byLabel['columns'], $catalog), 'target'));
        $this->assertSame(['label', 'label', 'label'], array_column(CsvImportMapping::auto($byLabel['columns'], $catalog), 'how'));

        // The key column left out: refused; the whole answer and a column both mapped: refused
        $this->assertSame(['“Team”: map its key column “Team — Team Number”; the other columns are read from the question\'s table.'],
            CsvImportMapping::problems([0 => ['target' => 'uuid:1'], 1 => ['target' => 'field:10.1']], $catalog));
        $this->assertSame(['Columns B and C both hold “Team”: map one of them.'],
            CsvImportMapping::problems([0 => ['target' => 'uuid:1'], 1 => ['target' => 'field:10'], 2 => ['target' => 'field:10.2']], $catalog));
        // An older export holds the whole answer in one column: still read
        $old = CsvImportFile::parse(self::csv([['uuid:team', 'field:team:team'], ['Team', ''], ['UUID', 'Team'], [self::T, '{"1":"Oakbrook","2":"30"}']]));
        $m = CsvImportMapping::auto($old['columns'], $catalog);
        $this->assertSame(['uuid:1', 'field:10'], array_column($m, 'target'));
        $this->assertSame([10 => '{"1":"Oakbrook","2":"30"}'], CsvImportEntries::build($old['rows'], $m, $catalog)['entries'][0]['values']);
        $this->assertContains(['group' => 'Team', 'value' => 'field:10.2', 'label' => 'Team — Team Number'], CsvImportMapping::targets($catalog));
    }
}
