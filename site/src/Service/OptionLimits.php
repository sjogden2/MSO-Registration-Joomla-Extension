<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Database\DatabaseInterface;

/**
 * Choice option limits (field_config.optionLimits): how often each option is taken, and the check every write
 * runs before storing answers - public submit and edit, write back and the CSV import. Counts read the stored
 * answers inside the caller's transaction, so answers written earlier in the same import count too.
 * A multi-column question (13b step 5b, M6) has one limit per row, keyed by the row's key: a stored answer (the row
 * as JSON) counts for its key.
 */
final class OptionLimits
{
    public function __construct(private DatabaseInterface $db)
    {
    }

    /**
     * option => how many entries hold it, for one question; $excludeSubmissionId's answer is not counted.
     * $table: a multi-column question's table (its options are the rows' keys).
     */
    public function counts(int $fieldId, string $fieldType, ?int $excludeSubmissionId = null, ?array $table = null): array
    {
        $db = $this->db;
        $query = $db->getQuery(true)
            ->select($db->quoteName('value'))
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('field_id') . ' = ' . (int) $fieldId)
            ->where($db->quoteName('value') . ' != ' . $db->quote(''));
        if ($excludeSubmissionId) {
            $query->where($db->quoteName('submission_id') . ' != ' . (int) $excludeSubmissionId);
        }

        $counts = [];
        foreach ($db->setQuery($query)->loadColumn() as $value) {
            // Checkbox values are pipe-delimited
            $selected = self::split($fieldType, (string) $value, $table);
            foreach ($selected as $opt) {
                $opt = trim($opt);
                if ($opt !== '') {
                    $counts[$opt] = ($counts[$opt] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * Refuse options that have reached their limit. On edit only newly added options are checked: an option the
     * entry already holds stays valid even if its limit has since been lowered or overfilled.
     *
     * @param array    $values              fieldId => normalised value
     * @param array    $fieldDefs           fieldId => field definition (from SubmissionValidator::getFields)
     * @param int|null $excludeSubmissionId entry being edited (its current answer is not counted)
     * @param array    $previousValues      fieldId => value currently stored for the edited entry
     */
    public function check(array $values, array $fieldDefs, ?int $excludeSubmissionId = null, array $previousValues = []): void
    {
        foreach ($values as $fieldId => $answer) {
            $fieldDef = $fieldDefs[$fieldId] ?? null;
            $limits = $fieldDef->config['optionLimits'] ?? [];
            // Limits apply to choice fields; a RANK answer always contains every option
            if (!$fieldDef || empty($limits) || trim($answer) === ''
                || !in_array($fieldDef->field_type, ['MULTIPLE_CHOICE', 'CHECKBOX', 'LIST', 'DROPDOWN', MultiColumn::TYPE], true)) {
                continue;
            }

            $table = $fieldDef->field_type === MultiColumn::TYPE ? MultiColumn::table($fieldDef->config) : null;
            $counts = $this->counts((int) $fieldId, $fieldDef->field_type, $excludeSubmissionId, $table);
            $split = fn (string $v) => self::split($fieldDef->field_type, $v, $table);
            $alreadyHeld = $split((string) ($previousValues[$fieldId] ?? ''));

            foreach ($split($answer) as $opt) {
                if ($opt === '' || in_array($opt, $alreadyHeld, true)) continue;
                if (isset($limits[$opt]) && (int) $limits[$opt] > 0 && ($counts[$opt] ?? 0) >= (int) $limits[$opt]) {
                    $shown = $table !== null ? MultiColumn::text($table, $opt) : $opt;
                    throw new ValidationException(
                        'The option "' . $shown . '" has reached its capacity limit and can no longer be selected.'
                    );
                }
            }
        }
    }

    /** The options an answer holds: a checkbox answer's ticked ones, a multi-column answer's key, else the answer. */
    private static function split(string $fieldType, string $value, ?array $table): array
    {
        if ($table !== null) {
            return [MultiColumn::keyOf($table, $value)];
        }

        return array_map('trim', $fieldType === 'CHECKBOX' ? explode('|', $value) : [$value]);
    }
}
