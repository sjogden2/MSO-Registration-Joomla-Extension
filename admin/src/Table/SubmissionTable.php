<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;

class SubmissionTable extends Table
{
    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_submissions', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->uuid)) {
            $this->setError('UUID is required.');
            return false;
        }

        if (empty($this->tournament_id)) {
            $this->setError('Tournament ID is required.');
            return false;
        }

        if (empty($this->form_definition_id)) {
            $this->setError('Form definition ID is required.');
            return false;
        }

        return true;
    }

    public function store($updateNulls = true): bool
    {
        $date = Factory::getDate()->toSql();

        if (empty($this->id)) {
            $this->created = $date;
        }

        $this->modified = $date;

        return parent::store($updateNulls);
    }
}
