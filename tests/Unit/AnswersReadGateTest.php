<?php

use PHPUnit\Framework\TestCase;

/**
 * Every reader of an entry's answers goes through Answers (site/src/Service/Answers.php), which reads Display only
 * and Write back questions (#78, #80) from the entry above. Fails on any other code in site/src or admin/src that
 * reads the answers table, outside the allow-list below.
 */
class AnswersReadGateTest extends TestCase
{
    /** Files that may read the answers table directly, and why. */
    private const ALLOWED = [
        'site/src/Service/Answers.php' => 'the read path',
        'site/src/Service/ValueWriter.php' => 'the writer compares with the stored answers',
        'admin/src/Table/SubmissionValueTable.php' => 'the table class',
        // The schedule reads team, student and self-schedule answers by the schedule's field references, which point
        // at team and student questions (checked since 1.19.0), and slot usage across entries
        'site/src/Service/ScheduleValidator.php' => 'schedule field references and slot counts',
        'admin/src/Model/SchedulesolverModel.php' => 'schedule field references',
        'admin/src/Service/TeamRegistrations.php' => 'schedule field references',
        // Counts across entries of one question (option limits, answers a change would affect)
        'site/src/Model/FormModel.php' => 'getOptionUsageCounts(): option counts across entries',
        'admin/src/Service/SaveImpact.php' => 'answers of the edited question',
        'admin/src/Controller/FormfieldsController.php' => 'answers of the question being deleted',
    ];

    /** Lines of a FormModel read that are counts (getOptionUsageCounts), not an entry's answers. */
    private const FORM_MODEL_COUNTS = 'getOptionUsageCounts';

    /** Statements (split on ';') that read the answers table. */
    public static function reads(string $php): array
    {
        $found = [];
        foreach (explode(';', $php) as $statement) {
            if (str_contains($statement, '#__regforms_submission_values')
                && !preg_match('/insertObject\s*\(|->delete\s*\(|\b(INSERT|REPLACE)\s+INTO\b|\bDELETE\s+FROM\b/i', $statement)) {
                $found[] = trim(preg_replace('/\s+/', ' ', $statement));
            }
        }

        return $found;
    }

    public function testDetectsAReadAndIgnoresWrites(): void
    {
        $this->assertCount(1, self::reads("\$q->select('value')->from(\$db->quoteName('#__regforms_submission_values'));"));
        $this->assertCount(1, self::reads("\$q->join('INNER', \$db->quoteName('#__regforms_submission_values', 'sv') . ' ON x');"));
        $this->assertSame([], self::reads("\$db->insertObject('#__regforms_submission_values', \$row);"));
    }

    public function testOnlyAnswersReadsAnEntrysAnswers(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];
        foreach (['site/src', 'admin/src'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $rel = substr($file->getPathname(), strlen($root) + 1);
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $php = file_get_contents($file->getPathname());
                if ($rel === 'site/src/Model/FormModel.php') {
                    // Only the option counts may read directly: every other read in FormModel is an offender
                    $php = preg_replace('/public function ' . self::FORM_MODEL_COUNTS . '\b.*?\n    }\n/s', '', $php);
                } elseif (isset(self::ALLOWED[$rel])) {
                    continue;
                }
                foreach (self::reads($php) as $statement) {
                    $offenders[] = "$rel: " . substr($statement, 0, 160);
                }
            }
        }
        $this->assertSame([], $offenders, "Read an entry's answers through Answers (Display only and Write back questions read the entry above):\n" . implode("\n", $offenders));
        $this->assertFileExists("$root/site/src/Service/Answers.php");
    }
}
