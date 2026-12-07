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

        // The site reads the slug with the CMD filter; anything outside it would make the tournament unreachable
        if (empty($this->slug) || !preg_match('/^[A-Za-z0-9._-]+$/', $this->slug)) {
            $this->slug = OutputFilter::stringURLSafe($this->slug ?: $this->title);
        }

        // A digits-only slug would be read as a tournament ID by the site (FormModel::getTournament)
        if (ctype_digit((string) $this->slug)) {
            $this->setError('The URL slug cannot consist of digits only.');
            return false;
        }

        $db = $this->getDbo();
        $clash = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__regforms_tournaments'))
                ->where($db->quoteName('slug') . ' = ' . $db->quote($this->slug))
                ->where($db->quoteName('id') . ' != ' . (int) $this->id)
        )->loadResult();
        if ($clash) {
            $this->setError('Another tournament already uses the URL slug "' . $this->slug . '".');
            return false;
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
