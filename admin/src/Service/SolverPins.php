<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * The Schedule Solver's pins (plan Phase 7, U11; tech_docs/ADMIN.md "Schedule Solver"): times the admin fixed in a
 * self-schedule form's proposal, kept until Apply or Clear pins; and the record of each Apply (the self-schedule
 * entries it wrote), read by the Reminders page.
 */
class SolverPins
{
    public function __construct(private DatabaseInterface $db)
    {
    }

    /** @return array<int, array<int, array{start: string, userId: ?int, created: string}>> team entry id => field id => pin */
    public function forForm(int $formId): array
    {
        $db = $this->db;
        $out = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['submission_id', 'field_id', 'start_time', 'user_id', 'created']))
            ->from($db->quoteName('#__regforms_solver_pins'))
            ->where($db->quoteName('form_id') . ' = ' . $formId)
            ->order($db->quoteName('id') . ' ASC'))->loadObjectList() ?: [] as $row) {
            $out[(int) $row->submission_id][(int) $row->field_id] = ['start' => (string) $row->start_time,
                'userId' => $row->user_id !== null ? (int) $row->user_id : null, 'created' => (string) $row->created];
        }

        return $out;
    }

    /** Pin one cell (replacing its pin, if any). */
    public function set(int $formId, int $teamEntryId, int $fieldId, string $start, ?int $userId): void
    {
        $this->remove($formId, $teamEntryId, $fieldId);
        $row = (object) ['form_id' => $formId, 'submission_id' => $teamEntryId, 'field_id' => $fieldId, 'start_time' => $start,
            'user_id' => $userId, 'created' => gmdate('Y-m-d H:i:s')];
        $this->db->insertObject('#__regforms_solver_pins', $row);
    }

    public function remove(int $formId, int $teamEntryId, int $fieldId): void
    {
        $db = $this->db;
        $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__regforms_solver_pins'))
            ->where($db->quoteName('form_id') . ' = ' . $formId)
            ->where($db->quoteName('submission_id') . ' = ' . $teamEntryId)
            ->where($db->quoteName('field_id') . ' = ' . $fieldId))->execute();
    }

    /** @return int pins removed */
    public function clear(int $formId): int
    {
        $db = $this->db;
        $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__regforms_solver_pins'))
            ->where($db->quoteName('form_id') . ' = ' . $formId))->execute();

        return (int) $db->getAffectedRows();
    }

    /** @param int[] $entryIds the self-schedule entries written */
    public function recordApply(int $formId, array $entryIds, ?int $userId): void
    {
        $row = (object) ['form_id' => $formId, 'entries' => json_encode(array_values(array_map('intval', $entryIds))),
            'user_id' => $userId, 'applied_at' => gmdate('Y-m-d H:i:s')];
        $this->db->insertObject('#__regforms_solver_applies', $row);
    }

    /** @return array{appliedAt: string, entries: int[]}|null the form's last Apply (the self-schedule entries it wrote) */
    public function lastApply(int $formId): ?array
    {
        $db = $this->db;
        $row = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['entries', 'applied_at']))
            ->from($db->quoteName('#__regforms_solver_applies'))
            ->where($db->quoteName('form_id') . ' = ' . $formId)
            ->order($db->quoteName('id') . ' DESC'), 0, 1)->loadObject();

        return $row ? ['appliedAt' => (string) $row->applied_at, 'entries' => array_map('intval', (array) json_decode((string) $row->entries, true))] : null;
    }
}
