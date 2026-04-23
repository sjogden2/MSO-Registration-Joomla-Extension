<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

class ScheduleValidator
{
    private DatabaseInterface $db;

    public function __construct(DatabaseInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Build a full time string from separate day and startTime fields.
     * Returns "Day HH:MM" if day is present, or just "HH:MM" if not.
     */
    public function fullStartTime(array $ts): string
    {
        $day = $ts['day'] ?? '';
        $time = $ts['startTime'] ?? '';
        return $day !== '' ? $day . ' ' . $time : $time;
    }

    /**
     * Parse a schedule time string into minutes from midnight on day 0.
     * Accepts "Mon 09:00" (day + time) or "09:00" (time only).
     */
    public function parseScheduleTime(string $startTime): int
    {
        $dayOffsets = [
            'mon' => 0, 'tue' => 1, 'tues' => 1, 'wed' => 2,
            'thu' => 3, 'thurs' => 3, 'fri' => 4, 'sat' => 5, 'sun' => 6,
        ];

        $parts = preg_split('/\s+/', trim($startTime), 2);

        if (count($parts) === 2) {
            $dayKey = strtolower(rtrim($parts[0], '.'));
            $dayOffset = $dayOffsets[$dayKey] ?? 0;
            $timeParts = explode(':', $parts[1]);
            $hours = (int) ($timeParts[0] ?? 0);
            $minutes = (int) ($timeParts[1] ?? 0);
            return ($dayOffset * 24 * 60) + ($hours * 60) + $minutes;
        }

        // Time-only string (no day prefix), e.g. "09:00"
        $timeParts = explode(':', $parts[0]);
        $hours = (int) ($timeParts[0] ?? 0);
        $minutes = (int) ($timeParts[1] ?? 0);
        return ($hours * 60) + $minutes;
    }

    /**
     * Check if two time intervals overlap.
     */
    public function intervalsOverlap(int $startA, int $endA, int $startB, int $endB): bool
    {
        return $startA < $endB && $startB < $endA;
    }

    /**
     * Count how many submissions have selected each timeslot for a given SCHEDULE field.
     */
    public function getScheduleSlotUsageCounts(int $fieldId, ?int $excludeSubmissionId = null): array
    {
        $db = $this->db;
        $query = $db->getQuery(true)
            ->select([$db->quoteName('sv.value'), $db->quoteName('sv.submission_id')])
            ->from($db->quoteName('#__regforms_submission_values', 'sv'))
            ->where($db->quoteName('sv.field_id') . ' = ' . (int) $fieldId)
            ->where($db->quoteName('sv.value') . ' != ' . $db->quote(''));

        if ($excludeSubmissionId) {
            $query->where($db->quoteName('sv.submission_id') . ' != ' . (int) $excludeSubmissionId);
        }

        $values = $db->setQuery($query)->loadColumn();

        $counts = [];
        foreach ($values as $value) {
            $value = trim($value);
            if ($value === '') continue;

            $parts = array_map('trim', explode('|', $value));
            foreach ($parts as $part) {
                if ($part === '') continue;
                // Strip a trailing ":state" suffix (e.g. ":selected", ":preferred",
                // ":if_needed"). Leave bare "HH:MM" alone by only stripping when the
                // segment after the last colon is non-numeric.
                $colonPos = strrpos($part, ':');
                $slot = ($colonPos !== false && !ctype_digit(substr($part, $colonPos + 1)))
                    ? trim(substr($part, 0, $colonPos))
                    : $part;
                if ($slot !== '') {
                    $counts[$slot] = ($counts[$slot] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * Get the full schedule context needed by the frontend to render a SCHEDULE field.
     */
    public function getScheduleContext(int $fieldId, string $parentSubmissionUuid, ?string $editSubmissionUuid, callable $getFormDefinitionById): array
    {
        $db = $this->db;

        // 1. Load the SCHEDULE field definition
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('id') . ' = ' . (int) $fieldId);
        $fieldDef = $db->setQuery($query)->loadObject();

        if (!$fieldDef || $fieldDef->field_type !== 'SCHEDULE') {
            throw new \RuntimeException('Invalid schedule field.');
        }

        $fieldConfig = $fieldDef->field_config ? json_decode($fieldDef->field_config, true) : [];

        // 2. Load the form definition and its schedule_config
        $formDef = $getFormDefinitionById((int) $fieldDef->form_definition_id);
        if (!$formDef) {
            throw new \RuntimeException('Form definition not found.');
        }

        $schedConfig = !empty($formDef->schedule_config)
            ? (is_string($formDef->schedule_config) ? json_decode($formDef->schedule_config, true) : (array) $formDef->schedule_config)
            : [];

        $variant = $schedConfig['variant'] ?? 'single_select';
        $fieldRefs = $schedConfig['fieldRefs'] ?? [];
        $blockEvents = $schedConfig['blockEvents'] ?? [];

        $teamNumberFieldId = (int) ($fieldRefs['teamNumberFieldId'] ?? 0);
        $studentNameFieldId = (int) ($fieldRefs['studentNameFieldId'] ?? 0);
        $studentEventsFieldId = (int) ($fieldRefs['studentEventsFieldId'] ?? 0);

        // 3. Resolve parent submission
        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('uuid') . ' = ' . $db->quote($parentSubmissionUuid));
        $parentSubmissionId = (int) $db->setQuery($query)->loadResult();

        if (!$parentSubmissionId) {
            throw new \RuntimeException('Parent submission not found.');
        }

        // 4. Read team number from parent submission
        $teamNumber = '';
        if ($teamNumberFieldId) {
            $query = $db->getQuery(true)
                ->select($db->quoteName('value'))
                ->from($db->quoteName('#__regforms_submission_values'))
                ->where($db->quoteName('submission_id') . ' = ' . $parentSubmissionId)
                ->where($db->quoteName('field_id') . ' = ' . $teamNumberFieldId);
            $teamNumber = (string) $db->setQuery($query)->loadResult();
        }

        // 5. Load all student sub-form submissions (children of parent)
        $query = $db->getQuery(true)
            ->select('s.id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd')
                . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.parent_submission_id') . ' = ' . $parentSubmissionId)
            ->where($db->quoteName('fd.relationship_type') . ' = ' . $db->quote('sub_form'));
        $studentSubmissionIds = $db->setQuery($query)->loadColumn() ?: [];

        // 6. For each student, get their name and events
        $students = [];
        $eventFullName = $fieldConfig['fullName'] ?? '';

        foreach ($studentSubmissionIds as $studentSubId) {
            $studentSubId = (int) $studentSubId;

            $studentName = '';
            if ($studentNameFieldId) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName('value'))
                    ->from($db->quoteName('#__regforms_submission_values'))
                    ->where($db->quoteName('submission_id') . ' = ' . $studentSubId)
                    ->where($db->quoteName('field_id') . ' = ' . $studentNameFieldId);
                $studentName = (string) $db->setQuery($query)->loadResult();
            }

            $studentEvents = '';
            if ($studentEventsFieldId) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName('value'))
                    ->from($db->quoteName('#__regforms_submission_values'))
                    ->where($db->quoteName('submission_id') . ' = ' . $studentSubId)
                    ->where($db->quoteName('field_id') . ' = ' . $studentEventsFieldId);
                $studentEvents = (string) $db->setQuery($query)->loadResult();
            }

            $eventList = $studentEvents ? array_map('trim', explode('|', $studentEvents)) : [];

            if (!in_array($eventFullName, $eventList)) {
                continue;
            }

            // 7. Compute blocked intervals for this student
            $blockedIntervals = [];
            $passingTimeIntervals = [];

            foreach ($blockEvents as $be) {
                $beFullName = $be['fullName'] ?? '';
                $beAbbr = $be['abbreviation'] ?? '';
                $beLength = (int) ($be['length'] ?? 0);
                $bePassing = (int) ($be['passingTime'] ?? 0);
                $beTimeslots = $be['timeslots'] ?? [];

                if (!in_array($beFullName, $eventList)) {
                    continue;
                }

                foreach ($beTimeslots as $ts) {
                    $teams = array_map('trim', explode(',', $ts['teams'] ?? ''));
                    if (in_array($teamNumber, $teams)) {
                        $fullTime = $this->fullStartTime($ts);
                        $startMin = $this->parseScheduleTime($fullTime);
                        $endMin = $startMin + $beLength;

                        $blockedIntervals[] = [
                            'start' => $startMin,
                            'end' => $endMin,
                            'startTime' => $fullTime,
                            'abbreviation' => $beAbbr,
                            'fullName' => $beFullName,
                            'passingStart' => $startMin - $bePassing,
                            'passingEnd' => $endMin + $bePassing,
                            'passingLength' => $bePassing,
                        ];

                        if ($bePassing > 0) {
                            $passingTimeIntervals[] = [
                                'start' => $endMin,
                                'end' => $endMin + $bePassing,
                                'abbreviation' => $beAbbr,
                            ];
                            if ($startMin - $bePassing >= 0) {
                                $passingTimeIntervals[] = [
                                    'start' => $startMin - $bePassing,
                                    'end' => $startMin,
                                    'abbreviation' => $beAbbr,
                                ];
                            }
                        }
                    }
                }
            }

            $students[] = [
                'name' => $studentName,
                'blockedIntervals' => $blockedIntervals,
                'passingTimeIntervals' => $passingTimeIntervals,
            ];
        }

        // 9. Compute timeslot usage counts
        $excludeSubId = null;
        if ($editSubmissionUuid) {
            $query = $db->getQuery(true)
                ->select('id')
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('uuid') . ' = ' . $db->quote($editSubmissionUuid));
            $excludeSubId = (int) $db->setQuery($query)->loadResult() ?: null;
        }

        $usageCounts = $this->getScheduleSlotUsageCounts($fieldId, $excludeSubId);

        // 10. Build timeslot data with usage
        $timeslots = [];
        foreach (($fieldConfig['timeslots'] ?? []) as $ts) {
            $startTime = $this->fullStartTime($ts);
            $capacity = (int) ($ts['capacity'] ?? 1);
            if ($variant === 'availability') {
                $capacity = 0;
            }
            $timeslots[] = [
                'startTime' => $startTime,
                'capacity' => $capacity,
                'usedCount' => $usageCounts[$startTime] ?? 0,
            ];
        }

        return [
            'variant' => $variant,
            'eventFullName' => $eventFullName,
            'eventAbbreviation' => $fieldConfig['abbreviation'] ?? '',
            'eventLength' => (int) ($fieldConfig['length'] ?? 0),
            'passingTime' => (int) ($fieldConfig['passingTime'] ?? 0),
            'students' => $students,
            'timeslots' => $timeslots,
        ];
    }

    /**
     * Validate a schedule field selection during submission.
     */
    public function validateScheduleSelection(DatabaseInterface $db, array $fields, int $formDefId, ?int $excludeSubmissionId, callable $getFormDefinitionById): void
    {
        foreach ($fields as $field) {
            $fieldId = (int) ($field['fieldId'] ?? 0);
            if (!$fieldId || empty($field['answer'])) continue;

            $query = $db->getQuery(true)
                ->select([$db->quoteName('field_type'), $db->quoteName('field_config')])
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('id') . ' = ' . $fieldId);
            $fieldDef = $db->setQuery($query)->loadObject();

            if (!$fieldDef || $fieldDef->field_type !== 'SCHEDULE') continue;

            $config = $fieldDef->field_config ? json_decode($fieldDef->field_config, true) : [];
            $timeslotMap = [];
            foreach (($config['timeslots'] ?? []) as $ts) {
                $timeslotMap[$this->fullStartTime($ts)] = (int) ($ts['capacity'] ?? 1);
            }

            $answer = trim($field['answer']);
            $parts = array_map('trim', explode('|', $answer));
            foreach ($parts as $part) {
                if ($part === 'Will not participate') continue;
                $colonPos = strrpos($part, ':');
                if ($colonPos === false) {
                    throw new \RuntimeException('Invalid availability format.');
                }
                $slot = trim(substr($part, 0, $colonPos));
                // $pref = trim(substr($part, $colonPos + 1));

                if (!isset($timeslotMap[$slot])) {
                    throw new \RuntimeException('Invalid timeslot: ' . $slot);
                }
                $capacity = $timeslotMap[$slot];
                if ($capacity > 0) {
                    $counts = $this->getScheduleSlotUsageCounts($fieldId, $excludeSubmissionId);
                    $used = $counts[$slot] ?? 0;
                    if ($used >= $capacity) {
                        throw new \RuntimeException(
                            'The timeslot "' . $slot . '" has reached its capacity and can no longer be selected.'
                        );
                    }
                }
            }
        }
    }
}
