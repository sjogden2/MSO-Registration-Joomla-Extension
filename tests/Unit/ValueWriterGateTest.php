<?php

use PHPUnit\Framework\TestCase;

/**
 * Every write to the stored answers goes through ValueWriter, which records the change history (#81).
 * Fails on any other code in site/src or admin/src that inserts, updates or deletes answer rows.
 */
class ValueWriterGateTest extends TestCase
{
    private const WRITER = 'site/src/Service/ValueWriter.php';

    /** Statements (split on ';') that write the values table. */
    public static function writes(string $php): array
    {
        $found = [];
        foreach (explode(';', $php) as $statement) {
            $usesTable = str_contains($statement, '#__regforms_submission_values');
            $writes = preg_match('/insertObject\s*\(|updateObject\s*\(|->insert\s*\(|->update\s*\(|->delete\s*\(|\b(INSERT|REPLACE)\s+INTO\b|\bUPDATE\s+[`"\'#]|\bDELETE\s+FROM\b/i', $statement);
            $table = preg_match('/getTable\s*\(\s*[\'"]SubmissionValue[\'"]|new\s+SubmissionValueTable\b|SubmissionValueTable::class/', $statement);
            if (($usesTable && $writes) || $table) {
                $found[] = trim(preg_replace('/\s+/', ' ', $statement));
            }
        }
        return $found;
    }

    public function testDetectsEachKindOfWrite(): void
    {
        $samples = [
            "\$db->insertObject('#__regforms_submission_values', \$row);",
            "\$db->setQuery('INSERT INTO ' . \$db->quoteName('#__regforms_submission_values') . ' VALUES (1)')->execute();",
            "\$q = \$db->getQuery(true)->update(\$db->quoteName('#__regforms_submission_values'))->set('value = 1');",
            "\$q = \$db->getQuery(true)->delete(\$db->quoteName('#__regforms_submission_values'));",
            "\$t = \$this->getTable('SubmissionValue');",
        ];
        foreach ($samples as $sample) {
            $this->assertCount(1, self::writes($sample), $sample);
        }
        $this->assertSame([], self::writes("\$q->select('value')->from(\$db->quoteName('#__regforms_submission_values'));"));
    }

    public function testOnlyValueWriterWritesAnswers(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];
        foreach (['site/src', 'admin/src'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $rel = substr($file->getPathname(), strlen($root) + 1);
                if ($file->getExtension() !== 'php' || $rel === self::WRITER || $rel === 'admin/src/Table/SubmissionValueTable.php') {
                    continue;
                }
                foreach (self::writes(file_get_contents($file->getPathname())) as $statement) {
                    $offenders[] = "$rel: " . substr($statement, 0, 160);
                }
            }
        }
        $this->assertSame([], $offenders, "Answers must be written through ValueWriter (it records history):\n" . implode("\n", $offenders));
        $this->assertFileExists("$root/" . self::WRITER);
    }
}
