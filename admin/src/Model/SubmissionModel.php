<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Factory;

class SubmissionModel extends AdminModel
{
    protected $text_prefix = 'COM_REGFORMS_SUBMISSION';

    public function getTable($name = 'Submission', $prefix = 'Administrator', $options = [])
    {
        return parent::getTable($name, $prefix, $options);
    }

    public function getForm($data = [], $loadData = true): Form|bool
    {
        return false; // Submissions don't use Joomla form XML — they are dynamic
    }

    protected function loadFormData(): mixed
    {
        return $this->getItem();
    }

    /**
     * Get a submission with all its field values.
     */
    public function getSubmissionWithValues(int $submissionId): ?object
    {
        $db = $this->getDatabase();

        $submission = $this->getItem($submissionId);
        if (!$submission || !$submission->id) {
            return null;
        }

        // Load values with field metadata
        $query = $db->getQuery(true)
            ->select('sv.value, ff.id AS field_id, ff.label, ff.name, ff.field_type')
            ->from($db->quoteName('#__regforms_submission_values', 'sv'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('sv.field_id'))
            ->where($db->quoteName('sv.submission_id') . ' = ' . (int) $submissionId)
            ->order($db->quoteName('ff.sort_order') . ' ASC');

        $submission->values = $db->setQuery($query)->loadObjectList() ?: [];

        // Load child submissions
        $query = $db->getQuery(true)
            ->select('s.*, fd.relationship_type, fd.title AS form_title')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('LEFT', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.parent_submission_id') . ' = ' . (int) $submissionId);
        $submission->children = $db->setQuery($query)->loadObjectList() ?: [];

        return $submission;
    }

    /**
     * Get a submission by UUID.
     */
    public function getSubmissionByUuid(string $uuid): ?object
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('uuid') . ' = ' . $db->quote($uuid));

        return $db->setQuery($query)->loadObject();
    }

    /**
     * Get values for a submission as a key=>value map (field_name => value).
     */
    public function getValuesMap(int $submissionId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('ff.name, sv.value')
            ->from($db->quoteName('#__regforms_submission_values', 'sv'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('sv.field_id'))
            ->where($db->quoteName('sv.submission_id') . ' = ' . (int) $submissionId);

        $rows = $db->setQuery($query)->loadObjectList() ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[$row->name] = $row->value;
        }

        return $map;
    }
}
