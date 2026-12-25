<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * A team's number (or name) as the features that match teams read it from a stored answer (plan Phase 13b step 2):
 * a text or choice answer as it is, a multi-column answer by its key column. Every reader of a team field's stored
 * value goes through here, so the question can be either kind. Question types are read once per request.
 */
final class TeamKeys
{
    /** @var array<int, ?array> field id => the multi-column table, or null for any other question */
    private array $tables = [];

    public function __construct(private DatabaseInterface $db)
    {
    }

    /** The key of a stored answer to question $fieldId, trimmed ('' = none). */
    public function of(int $fieldId, string $value): string
    {
        $table = $this->table($fieldId);

        return $table === null ? trim($value) : MultiColumn::keyOf($table, $value);
    }

    /** The answer as people read it: the row of a multi-column answer, else the answer. */
    public function text(int $fieldId, string $value): string
    {
        $table = $this->table($fieldId);

        return $table === null ? trim($value) : MultiColumn::text($table, $value);
    }

    /** The table of a multi-column question, or null (any other question, or none). */
    public function table(int $fieldId): ?array
    {
        if (!array_key_exists($fieldId, $this->tables)) {
            $field = $fieldId ? $this->db->setQuery($this->db->getQuery(true)
                ->select($this->db->quoteName(['field_type', 'field_config']))
                ->from($this->db->quoteName('#__regforms_form_fields'))
                ->where($this->db->quoteName('id') . ' = ' . $fieldId))->loadObject() : null;
            $this->tables[$fieldId] = $field && $field->field_type === MultiColumn::TYPE ? MultiColumn::table($field->field_config) : null;
        }

        return $this->tables[$fieldId];
    }
}
