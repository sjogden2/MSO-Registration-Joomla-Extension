<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseDriver;

class SubmissionValueTable extends Table
{
    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_submission_values', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->submission_id)) {
            $this->setError('Submission ID is required.');
            return false;
        }

        if (empty($this->field_id)) {
            $this->setError('Field ID is required.');
            return false;
        }

        return true;
    }
}
