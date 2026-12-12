<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Site\Service\Answers;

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

        // Values with field metadata (Answers: a Display only or Write back question has the answer above)
        $answers = (new Answers($db))->forEntry((int) $submissionId);
        $submission->values = [];
        if ($answers) {
            $query = $db->getQuery(true)
                ->select('ff.id AS field_id, ff.label, ff.name, ff.field_type')
                ->from($db->quoteName('#__regforms_form_fields', 'ff'))
                ->whereIn($db->quoteName('ff.id'), array_keys($answers))
                ->order($db->quoteName('ff.sort_order') . ' ASC');
            foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
                $row->value = $answers[(int) $row->field_id];
                $submission->values[] = $row;
            }
        }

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
}
