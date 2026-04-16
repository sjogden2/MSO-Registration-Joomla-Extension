<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\Database\DatabaseDriver;

class TournamentTable extends Table
{
    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_tournaments', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->title)) {
            $this->setError('Tournament title is required.');
            return false;
        }

        if (empty($this->slug)) {
            $this->slug = OutputFilter::stringURLSafe($this->title);
        }

        if (empty($this->status)) {
            $this->status = 'draft';
        }

        return true;
    }

    public function store($updateNulls = false): bool
    {
        $date = Factory::getDate()->toSql();

        if (empty($this->id)) {
            $this->created = $date;
        }

        $this->modified = $date;

        return parent::store($updateNulls);
    }
}
