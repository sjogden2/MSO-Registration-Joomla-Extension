<?php

use PHPUnit\Framework\TestCase;

/**
 * Joomla's schema checker (System → Maintenance → Database) reads the type of a MODIFY/CHANGE statement as one
 * whitespace-delimited word, so `ENUM('a', 'b')` is read as `ENUM('a',` and reported as a wrong column forever
 * (tech_docs/MAINTENANCE.md, schema changes).
 */
class UpdateSqlSchemaCheckTest extends TestCase
{
    /** @return list<string> the column-type word Joomla would read from each MODIFY/CHANGE statement */
    private function typeWords(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $types = [];
        foreach (explode(';', $sql) as $statement) {
            $words = preg_split('/\s+/', trim($statement));
            if (isset($words[3]) && in_array(strtoupper($words[3]), ['MODIFY', 'CHANGE'], true)) {
                $types[] = $words[strtoupper($words[3]) === 'MODIFY' ? 5 : 6] ?? '';
            }
        }
        return $types;
    }

    public function testTheCheckerReadsTheWholeTypeOfAnEnumWithoutSpaces(): void
    {
        $this->assertSame(["ENUM('a','b')"], $this->typeWords("ALTER TABLE `#__t`\n MODIFY `c` ENUM('a','b') NOT NULL;"));
        $this->assertSame(["ENUM('a',"], $this->typeWords("ALTER TABLE `#__t`\n MODIFY `c` ENUM('a', 'b') NOT NULL;"));
    }

    public function testNoUpdateFileHasATypeTheCheckerCannotRead(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/admin/sql/updates/mysql/*.sql');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            foreach ($this->typeWords(file_get_contents($file)) as $type) {
                $this->assertSame(
                    substr_count($type, '('),
                    substr_count($type, ')'),
                    basename($file) . ": column type '$type' has spaces inside its parentheses; write ENUM('a','b')"
                );
            }
        }
    }
}
