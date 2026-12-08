<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * Deleting a submission with everything under it. parent_submission_id is ON DELETE SET NULL,
 * so descendants must be deleted explicitly or they are left as orphans; values cascade.
 * Used by the public delete (sub-form entries) and the admin delete (any entry).
 */
class SubmissionTree
{
    public function __construct(private DatabaseInterface $db)
    {
    }

    /**
     * IDs of every descendant of $submissionId, parents before their children.
     */
    public function descendantIds(int $submissionId): array
    {
        $ids = [];
        $level = [$submissionId];
        while ($level) {
            $level = array_map('intval', $this->db->setQuery(
                $this->db->getQuery(true)
                    ->select($this->db->quoteName('id'))
                    ->from($this->db->quoteName('#__regforms_submissions'))
                    ->where($this->db->quoteName('parent_submission_id') . ' IN (' . implode(',', array_map('intval', $level)) . ')')
            )->loadColumn() ?: []);
            $level = array_values(array_diff($level, $ids, [$submissionId]));
            array_push($ids, ...$level);
        }

        return $ids;
    }

    /**
     * What deleting $submissionId removes: [form title => count], the submission itself included.
     */
    public function deletionSummary(int $submissionId): array
    {
        $ids = array_merge([$submissionId], $this->descendantIds($submissionId));
        $rows = $this->db->setQuery(
            $this->db->getQuery(true)
                ->select([$this->db->quoteName('fd.title'), 'COUNT(*) AS ' . $this->db->quoteName('n')])
                ->from($this->db->quoteName('#__regforms_submissions', 's'))
                ->join('INNER', $this->db->quoteName('#__regforms_form_definitions', 'fd') . ' ON fd.id = s.form_definition_id')
                ->where('s.id IN (' . implode(',', $ids) . ')')
                ->group([$this->db->quoteName('fd.id'), $this->db->quoteName('fd.title'), $this->db->quoteName('fd.sort_order')])
                ->order($this->db->quoteName('fd.sort_order'))
        )->loadObjectList() ?: [];

        $summary = [];
        foreach ($rows as $row) {
            $summary[$row->title] = (int) $row->n;
        }

        return $summary;
    }

    /**
     * Delete the given submissions and all their descendants in one transaction.
     *
     * @return int Number of submissions deleted
     */
    public function delete(array $submissionIds): int
    {
        $ids = [];
        foreach (array_map('intval', $submissionIds) as $id) {
            $ids[] = $id;
            array_push($ids, ...$this->descendantIds($id));
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return 0;
        }

        $this->db->transactionStart();
        try {
            // Children first, so no row is ever left pointing at a deleted parent
            foreach (array_reverse($ids) as $id) {
                $this->db->setQuery(
                    $this->db->getQuery(true)
                        ->delete($this->db->quoteName('#__regforms_submissions'))
                        ->where($this->db->quoteName('id') . ' = ' . (int) $id)
                )->execute();
            }
            $this->db->transactionCommit();
        } catch (\Throwable $e) {
            $this->db->transactionRollback();
            throw $e;
        }

        return count($ids);
    }
}
