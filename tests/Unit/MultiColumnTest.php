<?php

use Joomla\Component\Regforms\Site\Service\MultiColumn;
use PHPUnit\Framework\TestCase;

/** The multi-column question: its table, the save check, the stored answer (site/src/Service/MultiColumn.php; plan Phase 13b). */
class MultiColumnTest extends TestCase
{
    private static function cases(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/multi-column-cases.json'), true);
    }

    /** The case file's long-cell marker ("@x300"), expanded */
    private static function expand(array $table): array
    {
        foreach ($table['rows'] ?? [] as $i => $row) {
            foreach ($row as $id => $cell) {
                if (preg_match('/^@x(\d+)$/', (string) $cell, $m)) {
                    $table['rows'][$i][$id] = str_repeat('x', (int) $m[1]);
                }
            }
        }

        return $table;
    }

    /** The team table of the examples: School, Team Number (key), Role */
    private static function teams(): array
    {
        return MultiColumn::table(['table' => [
            'columns' => [['id' => 1, 'label' => 'School Name', 'code' => 'school-name'], ['id' => 2, 'label' => 'Team Number', 'code' => 'team-number'], ['id' => 3, 'label' => 'Main/Alternate', 'code' => 'main-alternate']],
            'key' => 2, 'nextId' => 4,
            'rows' => [['1' => 'Oakbrook', '2' => '29', '3' => 'Main'], ['1' => 'Oakbrook Second', '2' => '30', '3' => 'Alternate'], ['1' => 'Lakeview', '2' => '31', '3' => '']],
        ]]);
    }

    public function testProblemCases(): void
    {
        foreach (self::cases()['problems'] as $case) {
            $this->assertSame($case['problems'], MultiColumn::problems(MultiColumn::table(['table' => self::expand($case['table'])])), $case['name']);
        }
    }

    public function testCellCases(): void
    {
        foreach (self::cases()['cell'] as $case) {
            $this->assertSame($case['cell'], MultiColumn::cell(MultiColumn::table(['table' => $case['table']]), $case['stored'], $case['column']), $case['name']);
        }
    }

    public function testColumnValuesAndOnly(): void
    {
        $table = MultiColumn::table(['table' => self::cases()['cell'][0]['table']]);
        $this->assertSame(['Main', 'Alternate'], MultiColumn::columnValues($table, 3), 'distinct, non-empty, in table order');
        $this->assertSame([], MultiColumn::columnValues($table, 9));
        $only = MultiColumn::only($table, [3]);
        $this->assertSame([2, 3], array_column($only['columns'], 'id'), 'the key and the rule\'s column');
        $this->assertSame([2 => '30', 3 => 'Alternate'], $only['rows'][1]);
        $this->assertSame('Alternate', MultiColumn::cell(MultiColumn::table(['table' => $only]), '30', 3), 'the cut-down table still resolves');
    }

    public function testShownCases(): void
    {
        foreach (self::cases()['shown'] as $case) {
            $table = MultiColumn::table(['table' => $case['table']]);
            $row = [];
            foreach ($case['row'] as $id => $cell) {
                $row[(int) $id] = $cell;
            }
            $this->assertSame($case['shown'], MultiColumn::shown($table, $row));
        }
    }

    public function testTableReadsJsonOrArrayAndDropsJunk(): void
    {
        $json = json_encode(['table' => ['columns' => [['id' => 1, 'label' => ' A ', 'code' => 'a'], 'junk', ['id' => 2, 'label' => 'B', 'code' => 'b']], 'key' => '2',
            'rows' => [['1' => ' x ', '2' => 'y', '9' => 'unknown column'], 'junk', ['2' => ['nested']]]]]);
        $table = MultiColumn::table($json);
        $this->assertSame([['id' => 1, 'label' => 'A', 'code' => 'a'], ['id' => 2, 'label' => 'B', 'code' => 'b']], $table['columns']);
        $this->assertSame(2, $table['key']);
        // A row keeps the cells of the table's columns only; a cell that is not text is blank
        $this->assertSame([[1 => 'x', 2 => 'y'], [1 => '', 2 => ''], [1 => '', 2 => '']], $table['rows']);
        $this->assertSame(3, $table['nextId']);
        $this->assertSame([], MultiColumn::table(null)['columns']);
        $this->assertSame([], MultiColumn::table('not json')['columns']);
        $this->assertSame(1, MultiColumn::table([])['nextId']);
    }

    public function testNextIdNeverReusesAColumnId(): void
    {
        $table = MultiColumn::table(['table' => ['columns' => [['id' => 1, 'label' => 'A', 'code' => 'a']], 'key' => 1, 'nextId' => 5, 'rows' => []]]);
        $this->assertSame(5, $table['nextId']);
        $table = MultiColumn::table(['table' => ['columns' => [['id' => 7, 'label' => 'A', 'code' => 'a']], 'key' => 7, 'nextId' => 2, 'rows' => []]]);
        $this->assertSame(8, $table['nextId'], 'a nextId behind the highest id is corrected');
    }

    public function testStoredIsTheWholeRowByColumnIdInColumnOrder(): void
    {
        $t = self::teams();
        $this->assertSame('{"1":"Oakbrook Second","2":"30","3":"Alternate"}', MultiColumn::stored($t, $t['rows'][1]));
        $this->assertSame('{"1":"Lakeview","2":"31","3":""}', MultiColumn::stored($t, $t['rows'][2]));
        // Not ASCII-escaped, and a row of another cell order stores the same
        $t['rows'][0][1] = 'Académie';
        $this->assertSame('{"1":"Académie","2":"29","3":"Main"}', MultiColumn::stored($t, [3 => 'Main', 2 => '29', 1 => 'Académie']));
    }

    public function testAnswerToStoredTakesAKeyOrAStoredRow(): void
    {
        $t = self::teams();
        $want = '{"1":"Oakbrook Second","2":"30","3":"Alternate"}';
        $this->assertSame($want, MultiColumn::answerToStored($t, '30'));
        $this->assertSame($want, MultiColumn::answerToStored($t, ' 30 '));
        // A stored row is matched by its key: the table's current cells win over the stored ones
        $this->assertSame($want, MultiColumn::answerToStored($t, '{"1":"Oakbrook 2nd (old name)","2":"30","3":"Alternate"}'));
        $this->assertNull(MultiColumn::answerToStored($t, '99'));
        $this->assertNull(MultiColumn::answerToStored($t, ''));
        $this->assertNull(MultiColumn::answerToStored($t, 'Oakbrook Second'), 'a cell that is not the key is not an answer');
        $this->assertNull(MultiColumn::answerToStored($t, '{"1":"Oakbrook","2":"99","3":"Main"}'));
    }

    public function testResolveFollowsTheTableByKeyAndFallsBackToTheStoredRow(): void
    {
        $t = self::teams();
        // Renamed in the table: the entry shows the new name
        $r = MultiColumn::resolve($t, '{"1":"Oakbrook 2nd (old name)","2":"30","3":"Alternate"}');
        $this->assertTrue($r['known']);
        $this->assertSame('30', $r['key']);
        $this->assertSame('Oakbrook Second', $r['row'][1]);
        // Deleted from the table: the stored row is what it was answered with
        $gone = MultiColumn::resolve($t, '{"1":"Hillside","2":"77","3":"Main"}');
        $this->assertFalse($gone['known']);
        $this->assertSame('77', $gone['key']);
        $this->assertSame('Hillside', $gone['row'][1]);
        $this->assertSame('Hillside — 77 — Main', MultiColumn::text($t, '{"1":"Hillside","2":"77","3":"Main"}'));
        // Plain text (a Dropdown question changed to this type) is a key
        $this->assertSame('Oakbrook Second — 30 — Alternate', MultiColumn::text($t, '30'));
        $this->assertSame('77', MultiColumn::text($t, '77'));
        $this->assertSame('', MultiColumn::text($t, ''));
        $this->assertSame('', MultiColumn::keyOf($t, ''));
    }

    public function testAnotherKeyColumnStillResolvesStoredRows(): void
    {
        // The key moved from Team Number to School Name: stored rows hold every cell, so they still match
        $t = self::teams();
        $t['key'] = 1;
        $this->assertSame('Oakbrook Second', MultiColumn::keyOf($t, '{"1":"Oakbrook Second","2":"30","3":"Alternate"}'));
        $this->assertTrue(MultiColumn::resolve($t, '{"1":"Oakbrook Second","2":"30","3":"Alternate"}')['known']);
    }

    public function testKeepStoredIgnoresCellsEditedInTheTable(): void
    {
        $t = self::teams();
        $stored = '{"1":"Oakbrook 2nd (old name)","2":"30","3":"Alternate"}';
        $fresh = MultiColumn::answerToStored($t, '30');
        $this->assertSame($stored, MultiColumn::keepStored($t, $fresh, $stored), 'same key: the stored row stays, so an edit records no change');
        $this->assertSame($fresh, MultiColumn::keepStored($t, $fresh, '{"1":"Oakbrook","2":"29","3":"Main"}'), 'another key: the new row');
        $this->assertSame($fresh, MultiColumn::keepStored($t, $fresh, null), 'no stored answer');
        $this->assertSame($fresh, MultiColumn::keepStored($t, $fresh, ''), 'an empty stored answer');
        $this->assertSame($fresh, MultiColumn::keepStored($t, $fresh, '30'), 'a plain key is upgraded to the stored row');
    }

    public function testChoicesAndKeysFollowTheKeyColumn(): void
    {
        $t = self::teams();
        $this->assertSame(['29', '30', '31'], MultiColumn::keys($t));
        $this->assertSame([['value' => '30', 'text' => 'Oakbrook Second — 30 — Alternate']], array_values(array_filter(MultiColumn::choices($t), fn ($c) => $c['value'] === '30')));
        $t['key'] = 1;
        $this->assertSame(['Oakbrook', 'Oakbrook Second', 'Lakeview'], MultiColumn::keys($t));
        $t['rows'][1][1] = '';
        $this->assertSame(['Oakbrook', 'Lakeview'], MultiColumn::keys($t), 'a row without a key is not a choice');
    }

    /** One cell of an answer (placeholders, CSV), and the column renames of a save (Phase 13b step 3). */
    public function testACellOfAnAnswerAndTheColumnsASaveRenames(): void
    {
        $table = MultiColumn::table(['table' => ['columns' => [['id' => 1, 'label' => 'School', 'code' => 'school'], ['id' => 2, 'label' => 'Number', 'code' => 'number']],
            'key' => 2, 'nextId' => 3, 'rows' => [['1' => 'Oakbrook Renamed', '2' => '30']]]]);
        $this->assertSame('Oakbrook Renamed', MultiColumn::cell($table, '{"1":"Oakbrook","2":"30"}', 1), 'the table\'s current cell for the key');
        $this->assertSame('Gone School', MultiColumn::cell($table, '{"1":"Gone School","2":"99"}', 1), 'a row the table lost: the stored cell');
        $this->assertSame('30', MultiColumn::cell($table, '30', 2), 'a plain key');
        $this->assertSame('', MultiColumn::cell($table, '99', 1), 'a plain key the table lacks: no other cell');
        $this->assertSame('', MultiColumn::cell($table, '', 1));
        $this->assertSame(['id' => 1, 'label' => 'School', 'code' => 'school'], MultiColumn::columnByCode($table, 'school'));
        $this->assertNull(MultiColumn::columnByCode($table, 'nope'));
        $after = $table;
        $after['columns'][0]['code'] = 'school-name';
        unset($after['columns'][1]);
        $this->assertSame(['school' => 'school-name'], MultiColumn::columnRenames($table, $after), 'a removed column is no rename');
        $this->assertSame([], MultiColumn::columnRenames($table, $table));
    }
}
