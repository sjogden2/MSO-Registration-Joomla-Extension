<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Database\DatabaseInterface;

class ScheduleValidator
{
    /** Selection states a stored value may carry, per schedule variant (mirrors schedule-timeline.js). */
    public const VARIANT_STATES = [
        'single_select' => ['selected'],
        'availability' => ['preferred', 'available', 'if_needed', 'not_available'],
    ];

    public const NOT_PARTICIPATING = 'Will not participate';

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

        return self::tallySlotValues($db->setQuery($query)->loadColumn() ?: []);
    }

    /**
     * Count timeslot usage from stored SCHEDULE values.
     * Values look like "Mon 09:00:selected" or "Mon 09:00:preferred | Mon 09:20:if_needed";
     * a trailing ":state" is stripped, a bare "HH:MM" is kept as is.
     */
    public static function tallySlotValues(array $values): array
    {
        $counts = [];
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value === '') continue;

            foreach (array_map('trim', explode('|', $value)) as $part) {
                if ($part === '') continue;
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
     * Read a form definition's schedule_config as an array.
     */
    public static function scheduleConfigOf(?object $formDef): array
    {
        if (!$formDef || empty($formDef->schedule_config)) {
            return [];
        }

        return is_string($formDef->schedule_config)
            ? (json_decode($formDef->schedule_config, true) ?: [])
            : (array) $formDef->schedule_config;
    }

    /**
     * Get the full schedule context needed by the frontend to render a SCHEDULE field.
     *
     * The parent (team) submission is taken from the submission being edited when $editSubmissionUuid
     * is given, so edit pages never need to expose the parent's UUID to the browser.
     * $isManager: the visitor has core.manage (sees draft tournaments, for the preview).
     */
    public function getScheduleContext(int $fieldId, string $parentSubmissionUuid, ?string $editSubmissionUuid, callable $getFormDefinitionById, bool $isManager = false): array
    {
        $db = $this->db;

        // 1. Load the SCHEDULE field definition
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('id') . ' = ' . (int) $fieldId);
        $fieldDef = $db->setQuery($query)->loadObject();

        if (!$fieldDef || $fieldDef->field_type !== 'SCHEDULE') {
            throw new ValidationException('Invalid schedule field.');
        }

        $fieldConfig = $fieldDef->field_config ? json_decode($fieldDef->field_config, true) : [];

        // 2. Load the form definition and its schedule_config
        $formDef = $getFormDefinitionById((int) $fieldDef->form_definition_id);
        if (!$formDef) {
            throw new ValidationException('Form definition not found.');
        }

        // Schedule data is visible only where the tournament's pages are
        $status = (string) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('status'))
                ->from($db->quoteName('#__regforms_tournaments'))
                ->where($db->quoteName('id') . ' = ' . (int) $formDef->tournament_id)
        )->loadResult();
        if (!TournamentStatus::isPublic($status, $isManager)) {
            throw new ValidationException('Invalid schedule field.');
        }

        $schedConfig = self::scheduleConfigOf($formDef);

        $variant = $schedConfig['variant'] ?? 'single_select';
        $fieldRefs = $schedConfig['fieldRefs'] ?? [];
        $blockEvents = $schedConfig['blockEvents'] ?? [];

        $teamNumberFieldId = (int) ($fieldRefs['teamNumberFieldId'] ?? 0);
        $studentNameFieldId = (int) ($fieldRefs['studentNameFieldId'] ?? 0);
        $studentEventsFieldId = (int) ($fieldRefs['studentEventsFieldId'] ?? 0);

        // 3. Resolve the parent submission and check it is a parent of this field's form
        $excludeSubId = null;
        if ($editSubmissionUuid) {
            $edit = $this->loadSubmission(SubmissionValidator::assertUuid($editSubmissionUuid));
            if (!$edit || (int) $edit->form_definition_id !== (int) $formDef->id) {
                throw new ValidationException('Submission not found.');
            }
            $excludeSubId = (int) $edit->id;
            $parentSubmissionId = (int) $edit->parent_submission_id;
        } else {
            $parent = $this->loadSubmission(SubmissionValidator::assertUuid($parentSubmissionUuid));
            if (!$parent || (int) $parent->form_definition_id !== (int) $formDef->parent_form_id) {
                throw new ValidationException('Parent submission not found.');
            }
            $parentSubmissionId = (int) $parent->id;
        }

        if (!$parentSubmissionId) {
            throw new ValidationException('Parent submission not found.');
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

        // 9. Compute timeslot usage counts (excluding the submission being edited)
        $usageCounts = $this->getScheduleSlotUsageCounts($fieldId, $excludeSubId);

        // 10. Build timeslot data with usage
        $timeslots = [];
        foreach (($fieldConfig['timeslots'] ?? []) as $ts) {
            $startTime = $this->fullStartTime($ts);
            $capacity = $variant === 'availability' ? 0 : (int) ($ts['capacity'] ?? 1);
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
     * Validate SCHEDULE answers of one section.
     *
     * single_select: at most one slot, state "selected", per-slot capacity enforced (0 = unlimited).
     * availability:  any number of slots with an availability state; capacity does not apply.
     *
     * @param array    $values               fieldId => stored value (already normalised)
     * @param object   $formDef              The section's form definition (carries schedule_config)
     * @param int|null $excludeSubmissionId  Submission being edited (its own selection is not counted)
     * @param array    $previousValues       fieldId => value stored for the edited submission; slots it
     *                                       already holds are not re-checked against capacity
     */
    public function validateScheduleSelection(array $values, object $formDef, array $fieldDefs, ?int $excludeSubmissionId, array $previousValues = []): void
    {
        $variant = self::scheduleConfigOf($formDef)['variant'] ?? 'single_select';
        $allowedStates = self::VARIANT_STATES[$variant] ?? self::VARIANT_STATES['single_select'];

        foreach ($values as $fieldId => $answer) {
            $fieldDef = $fieldDefs[$fieldId] ?? null;
            if (!$fieldDef || $fieldDef->field_type !== 'SCHEDULE') {
                continue;
            }

            $answer = trim($answer);
            if ($answer === '' || $answer === self::NOT_PARTICIPATING) {
                continue;
            }

            $timeslotCapacity = [];
            foreach (($fieldDef->config['timeslots'] ?? []) as $ts) {
                $timeslotCapacity[$this->fullStartTime($ts)] = (int) ($ts['capacity'] ?? 1);
            }

            $parts = array_map('trim', explode('|', $answer));
            if ($variant === 'single_select' && count($parts) > 1) {
                throw new ValidationException('"' . $fieldDef->label . '": choose only one timeslot.');
            }

            $alreadyHeld = array_keys(self::tallySlotValues([(string) ($previousValues[$fieldId] ?? '')]));

            $counts = null;
            foreach ($parts as $part) {
                $colonPos = strrpos($part, ':');
                if ($colonPos === false) {
                    throw new ValidationException('"' . $fieldDef->label . '": invalid timeslot selection.');
                }
                $slot = trim(substr($part, 0, $colonPos));
                $state = trim(substr($part, $colonPos + 1));

                if (!isset($timeslotCapacity[$slot])) {
                    throw new ValidationException('"' . $fieldDef->label . '": invalid timeslot ' . $slot . '.');
                }
                if (!in_array($state, $allowedStates, true)) {
                    throw new ValidationException('"' . $fieldDef->label . '": invalid selection for ' . $slot . '.');
                }

                $capacity = $variant === 'availability' ? 0 : $timeslotCapacity[$slot];
                if ($capacity > 0 && !in_array($slot, $alreadyHeld, true)) {
                    $counts ??= $this->getScheduleSlotUsageCounts((int) $fieldId, $excludeSubmissionId);
                    if (($counts[$slot] ?? 0) >= $capacity) {
                        throw new ValidationException(
                            'The timeslot "' . $slot . '" has reached its capacity and can no longer be selected.'
                        );
                    }
                }
            }
        }
    }

    private function loadSubmission(string $uuid): ?object
    {
        $db = $this->db;

        return $db->setQuery(
            $db->getQuery(true)
                ->select(['id', 'form_definition_id', 'parent_submission_id', 'tournament_id'])
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('uuid') . ' = ' . $db->quote($uuid))
        )->loadObject() ?: null;
    }
}
