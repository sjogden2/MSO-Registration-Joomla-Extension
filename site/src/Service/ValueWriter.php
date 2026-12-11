<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/**
 * The only writer of stored answers (#__regforms_submission_values). Records each change of an existing
 * entry's answer in #__regforms_value_history when the tournament tracks history (#81), in the caller's
 * transaction. Gate: tests/Unit/ValueWriterGateTest.php. Design: tech_docs/design/value-history.md.
 */
final class ValueWriter
{
    /** How an answer changed (history `source`). */
    public const EDIT = 'edit';
    public const SOLVER = 'solver';
    public const WRITE_BACK = 'write_back';
    public const RULE = 'rule';
    public const IMPORT = 'import';

    public function __construct(private DatabaseInterface $db)
    {
    }

    /** The first answers of a new entry: stored, not history. */
    public function insertNew(int $submissionId, array $values): void
    {
        foreach ($values as $fieldId => $value) {
            $row = (object) ['submission_id' => $submissionId, 'field_id' => (int) $fieldId, 'value' => (string) $value];
            $this->db->insertObject('#__regforms_submission_values', $row);
        }
    }

    /**
     * Store answers of an existing entry; answers that differ from the stored ones are recorded.
     *
     * @param array<int, string> $values field id => answer ('' = no answer)
     * @param int|null $userId   the Joomla user making the change; null = the current user, if logged in
     * @return int[] ids of the fields whose answer changed
     */
    public function change(int $submissionId, array $values, string $source, ?int $userId = null, ?int $viaSubmissionId = null): array
    {
        if (!$values) {
            return [];
        }
        $db = $this->db;
        $stored = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['field_id', 'value']))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('submission_id') . ' = ' . $submissionId)
            ->whereIn($db->quoteName('field_id'), array_map('intval', array_keys($values))))->loadAssocList('field_id', 'value') ?: [];

        $changed = [];
        foreach ($values as $fieldId => $value) {
            $fieldId = (int) $fieldId;
            $value = (string) $value;
            $exists = array_key_exists($fieldId, $stored);
            if ($exists && (string) $stored[$fieldId] === $value) {
                continue;
            }
            $db->setQuery(
                'INSERT INTO ' . $db->quoteName('#__regforms_submission_values')
                . ' (' . $db->quoteName('submission_id') . ', ' . $db->quoteName('field_id') . ', ' . $db->quoteName('value') . ')'
                . ' VALUES (' . $submissionId . ', ' . $fieldId . ', ' . $db->quote($value) . ')'
                . ' ON DUPLICATE KEY UPDATE ' . $db->quoteName('value') . ' = VALUES(' . $db->quoteName('value') . ')'
            )->execute();
            // No answer before and none now (a blank stored for an unanswered question) is not a change
            $old = $exists ? self::answerOrNull((string) $stored[$fieldId]) : null;
            if ($old !== self::answerOrNull($value)) {
                $changed[$fieldId] = [$old, self::answerOrNull($value)];
            }
        }

        if ($changed && $this->tracksHistory($submissionId)) {
            $userId ??= self::currentUserId();
            $now = Factory::getDate()->toSql();
            foreach ($changed as $fieldId => [$old, $new]) {
                $row = (object) [
                    'submission_id' => $submissionId,
                    'field_id' => $fieldId,
                    'old_value' => $old,
                    'new_value' => $new,
                    'changed_at' => $now,
                    'source' => $source,
                    'via_submission_id' => $viaSubmissionId,
                    'user_id' => $userId ?: null,
                ];
                $db->insertObject('#__regforms_value_history', $row);
            }
        }

        return array_keys($changed);
    }

    private function tracksHistory(int $submissionId): bool
    {
        $db = $this->db;

        return (bool) $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('t.track_history'))
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('s.tournament_id'))
            ->where($db->quoteName('s.id') . ' = ' . $submissionId))->loadResult();
    }

    private static function answerOrNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private static function currentUserId(): ?int
    {
        $user = Factory::getApplication()->getIdentity();

        return $user && $user->id ? (int) $user->id : null;
    }
}
