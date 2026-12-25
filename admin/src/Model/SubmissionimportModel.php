<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Component\Regforms\Administrator\Service\CsvImport;
use Joomla\Component\Regforms\Administrator\Service\CsvImportEntries;
use Joomla\Component\Regforms\Administrator\Service\CsvImportFile;
use Joomla\Component\Regforms\Administrator\Service\CsvImportMapping;

/**
 * CSV import (tech_docs/ADMIN.md "CSV import"): the uploaded file is staged in the admin's session (its text, the
 * "Insert as new copies" choice and the column choices) from upload until Import or Cancel.
 */
class SubmissionimportModel extends BaseDatabaseModel
{
    public static function sessionKey(int $tournamentId): string
    {
        return 'com_regforms.import.' . $tournamentId;
    }

    /** The staged import of a tournament, or null. */
    public function staged(int $tournamentId): ?array
    {
        $s = Factory::getApplication()->getSession()->get(self::sessionKey($tournamentId));

        return is_array($s) && isset($s['text']) ? $s : null;
    }

    public function stage(int $tournamentId, array $staged): void
    {
        Factory::getApplication()->getSession()->set(self::sessionKey($tournamentId), $staged);
    }

    public function clear(int $tournamentId): void
    {
        Factory::getApplication()->getSession()->clear(self::sessionKey($tournamentId));
    }

    /**
     * Everything the map and preview screens show, from the staged file.
     *
     * @return array{file: array, catalog: array, mapping: array, targets: array, problems: string[], notInFile: array}
     */
    public function mapping(int $tournamentId, array $staged): array
    {
        $file = CsvImportFile::parse($staged['text']);
        $catalog = (new CsvImport($this->getDatabase(), $tournamentId))->catalog();
        $mapping = isset($staged['choices'])
            ? CsvImportMapping::chosen($file['columns'], $catalog, $staged['choices'])
            : CsvImportMapping::auto($file['columns'], $catalog);
        $covered = array_flip(array_column($mapping, 'target'));
        $notInFile = [];
        foreach ($catalog as $form) {
            foreach ($form['fields'] as $field) {
                // A multi-column question is in the file through its whole-answer column or its key column (Phase 13b)
                $keyColumn = array_values(array_filter($field['columns'] ?? [], fn ($c) => $c['key']))[0]['id'] ?? null;
                if ($field['copy'] === null && !isset($covered['field:' . $field['id']])
                    && ($keyColumn === null || !isset($covered['field:' . $field['id'] . '.' . $keyColumn]))) {
                    $notInFile[$form['title']][] = $field['label'];
                }
            }
        }

        return [
            'file' => $file,
            'catalog' => $catalog,
            'mapping' => $mapping,
            'targets' => CsvImportMapping::targets($catalog),
            'problems' => CsvImportMapping::problems($mapping, $catalog),
            'notInFile' => $notInFile,
        ];
    }

    /**
     * The import pass: a preview (rolled back) or the import ($commit with the preview's fingerprint).
     * File-level problems (mapping, rows) stop it before any entry is checked.
     */
    public function run(int $tournamentId, array $staged, bool $commit = false, bool $bypass = false, ?string $fingerprint = null): array
    {
        $m = $this->mapping($tournamentId, $staged);
        $built = $m['problems'] ? ['entries' => [], 'problems' => []] : CsvImportEntries::build($m['file']['rows'], $m['mapping'], $m['catalog']);
        $fileProblems = array_merge($m['problems'], $built['problems']);
        if ($fileProblems) {
            return $m + ['fileProblems' => $fileProblems, 'result' => null];
        }
        $result = (new CsvImport($this->getDatabase(), $tournamentId))->run(
            $built['entries'],
            !empty($staged['copies']),
            $commit,
            $bypass,
            $fingerprint,
            (int) Factory::getApplication()->getIdentity()->id
        );

        return $m + ['fileProblems' => [], 'result' => $result];
    }
}
