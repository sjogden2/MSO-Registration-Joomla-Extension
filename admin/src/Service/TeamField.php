<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * A root form's team field (plan Phase 7, U3/U6): a one-choice question of that form whose options are the
 * expected teams. One check for the form editor's save, the field editor's type change and the Submissions page.
 */
final class TeamField
{
    /** Question types with one choice per entry */
    public const TYPES = ['LIST', 'MULTIPLE_CHOICE'];

    /** Why $field cannot be the team field of form $formId, or null. $field null = no such question. */
    public static function problem(?object $field, int $formId): ?string
    {
        if ($field === null || (int) $field->form_definition_id !== $formId) {
            return 'The team field must be a question of this form.';
        }
        if (!in_array($field->field_type, self::TYPES, true)) {
            return 'The team field "' . $field->label . '" must be a Dropdown or Multiple Choice question (one choice per entry).';
        }

        return null;
    }

    public static function load(DatabaseInterface $db, int $fieldId): ?object
    {
        return $db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'field_type', 'label', 'options'])
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('id') . ' = ' . $fieldId))->loadObject() ?: null;
    }

    /** Titles of the forms whose team field is $fieldId */
    public static function formsUsing(DatabaseInterface $db, int $fieldId): array
    {
        if (!$fieldId) {
            return [];
        }

        return $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('title'))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('team_field_id') . ' = ' . $fieldId))->loadColumn() ?: [];
    }

    /** The options of a stored field row, as strings */
    public static function options(object $field): array
    {
        $options = is_string($field->options) ? json_decode($field->options, true) : $field->options;

        return array_map('strval', is_array($options) ? $options : []);
    }
}
