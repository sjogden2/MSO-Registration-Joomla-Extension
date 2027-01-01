<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

/**
 * Schedule event names (a SCHEDULE field's "Full Event Name", a block event's full name) must be a choice of
 * the Student Events Field named by the form's schedule configuration (`fieldRefs.studentEventsFieldId`):
 * the schedule matches them to students' answers by text (ScheduleValidator). Choices have no ids, so the
 * name is stored as text; the editors offer the choices as a dropdown, and saves are refused when a name is
 * not a choice (tech_docs/ADMIN.md, "Schedule event names"; plan Phase 4, N9).
 */
final class ScheduleEvents
{
    /** The messages media/js/event-names.js repeats before Save (the editors' views load them). */
    public const SCRIPT_KEYS = ['COM_REGFORMS_ERR_EVENT_NO_EVENTS_FIELD', 'COM_REGFORMS_ERR_EVENT_NO_CHOICES', 'COM_REGFORMS_ERR_EVENT_NONE',
        'COM_REGFORMS_ERR_EVENT_NOT_CHOICE', 'COM_REGFORMS_ERR_PASSING_NEGATIVE', 'COM_REGFORMS_BLOCK_EVENT_N', 'COM_REGFORMS_BLOCK_EVENT_N_ABBR',
        'COM_REGFORMS_EVENT_PICK_NO_FIELD', 'COM_REGFORMS_EVENT_PICK', 'COM_REGFORMS_EVENT_PICK_NO_CHOICES', 'COM_REGFORMS_EVENT_NOT_A_CHOICE_OPTION',
        'COM_REGFORMS_EVENT_NOT_A_CHOICE', 'COM_REGFORMS_EVENT_NOT_A_CHOICE_TITLE'];

    /**
     * Why $name cannot be saved as an event name, or null. $options: the Student Events Field's choices, or null
     * when the form's schedule configuration names no such field. $what: the thing being saved, for the message.
     */
    public static function nameError(string $name, ?array $options, string $eventsLabel, string $what): ?string
    {
        if ($options === null) {
            return Text::sprintf('COM_REGFORMS_ERR_EVENT_NO_EVENTS_FIELD', $what);
        }
        if (!$options) {
            return Text::sprintf('COM_REGFORMS_ERR_EVENT_NO_CHOICES', $what, $eventsLabel);
        }
        $name = trim($name);
        if ($name === '') {
            return Text::sprintf('COM_REGFORMS_ERR_EVENT_NONE', $what);
        }
        if (!in_array($name, array_map(fn ($o) => trim((string) $o), $options), true)) {
            return Text::sprintf('COM_REGFORMS_ERR_EVENT_NOT_CHOICE', $what, $name, $eventsLabel);
        }

        return null;
    }

    /** Why a passing time cannot be saved, or null: it is minutes between events, so never negative (#88). */
    public static function passingTimeError($value, string $what): ?string
    {
        if (is_numeric($value) && (int) $value < 0) {
            return Text::sprintf('COM_REGFORMS_ERR_PASSING_NEGATIVE', $what, (int) $value);
        }

        return null;
    }

    /** Why a schedule question's Timeslot Use cannot be saved, or null: absent, spread or cluster (Phase 13c step 3). */
    public static function timePreferenceError($value, string $what): ?string
    {
        if ($value !== null && !in_array($value, ['spread', 'cluster'], true)) {
            return Text::sprintf('COM_REGFORMS_ERR_TIME_PREFERENCE', $what, json_encode($value));
        }

        return null;
    }

    /** "Block event 2 (RH)": how block events are named in messages (numbered as saved). */
    private static function blockEventLabel(int $i, array $be): string
    {
        $abbr = trim((string) ($be['abbreviation'] ?? ''));

        return Text::sprintf($abbr !== '' ? 'COM_REGFORMS_BLOCK_EVENT_N_ABBR' : 'COM_REGFORMS_BLOCK_EVENT_N', $i + 1, $abbr);
    }

    /** passingTimeError() for each block event of a schedule configuration. @return string[] */
    public static function blockEventPassingErrors(array $blockEvents): array
    {
        $errors = [];
        foreach (array_values($blockEvents) as $i => $be) {
            if (is_array($be) && ($error = self::passingTimeError($be['passingTime'] ?? 0, self::blockEventLabel($i, $be))) !== null) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /** nameError() for each block event of a schedule configuration ("Block event 2 (RH)"). @return string[] */
    public static function blockEventErrors(array $blockEvents, ?array $options, string $eventsLabel): array
    {
        $errors = [];
        foreach (array_values($blockEvents) as $i => $be) {
            if (!is_array($be)) {
                continue;
            }
            $error = self::nameError((string) ($be['fullName'] ?? ''), $options, $eventsLabel, self::blockEventLabel($i, $be));
            if ($error !== null) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * The Student Events Field a schedule configuration names: ['id', 'label', 'options' => [string]], or null
     * when it names none or the field is gone. Options are [] for a field that is not a choice field.
     */
    public static function eventsField(DatabaseInterface $db, array $scheduleConfig): ?array
    {
        $id = (int) ($scheduleConfig['fieldRefs']['studentEventsFieldId'] ?? 0);
        $row = $id ? $db->setQuery($db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('label'), $db->quoteName('options')])
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('id') . ' = ' . $id))->loadObject() : null;
        if (!$row) {
            return null;
        }
        $options = json_decode((string) $row->options, true);

        return ['id' => (int) $row->id, 'label' => (string) $row->label, 'options' => is_array($options) ? array_values(array_map('strval', $options)) : []];
    }

    /** The stored schedule configuration of a form ([] when it has none). */
    public static function configOfForm(DatabaseInterface $db, int $formId): array
    {
        $json = $formId ? $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('schedule_config'))->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('id') . ' = ' . $formId))->loadResult() : null;

        return json_decode((string) $json, true) ?: [];
    }

    /**
     * Where a tournament's schedules use any of $names as an event name of Student Events Field $fieldId:
     * [name => ['schedule field "Label" of "Form"', 'block event 2 (R) of "Form"', …]].
     */
    public static function usages(DatabaseInterface $db, int $tournamentId, int $fieldId, array $names): array
    {
        $names = array_map(fn ($n) => trim((string) $n), $names);
        $found = [];
        $forms = $db->setQuery($db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('title'), $db->quoteName('schedule_config')])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
            ->order(['sort_order', 'id']))->loadObjectList() ?: [];
        foreach ($forms as $form) {
            $config = json_decode((string) $form->schedule_config, true) ?: [];
            if ((int) ($config['fieldRefs']['studentEventsFieldId'] ?? 0) !== $fieldId) {
                continue;
            }
            $fields = $db->setQuery($db->getQuery(true)
                ->select([$db->quoteName('label'), $db->quoteName('field_config')])
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $form->id)
                ->where($db->quoteName('field_type') . ' = ' . $db->quote('SCHEDULE'))
                ->order(['sort_order', 'id']))->loadObjectList() ?: [];
            foreach ($fields as $field) {
                $name = trim((string) ((json_decode((string) $field->field_config, true) ?: [])['fullName'] ?? ''));
                if (in_array($name, $names, true)) {
                    $found[$name][] = Text::sprintf('COM_REGFORMS_EVENT_USED_QUESTION', $field->label, $form->title);
                }
            }
            foreach (array_values(is_array($config['blockEvents'] ?? null) ? $config['blockEvents'] : []) as $i => $be) {
                $name = trim((string) ($be['fullName'] ?? ''));
                if (in_array($name, $names, true)) {
                    $abbr = trim((string) ($be['abbreviation'] ?? ''));
                    $found[$name][] = Text::sprintf($abbr !== '' ? 'COM_REGFORMS_EVENT_USED_BLOCK_ABBR' : 'COM_REGFORMS_EVENT_USED_BLOCK', $i + 1, $abbr, $form->title);
                }
            }
        }

        return $found;
    }
}
