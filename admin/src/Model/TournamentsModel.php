<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\QueryInterface;

class TournamentsModel extends ListModel
{
    public function __construct($config = [])
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [
                'id', 'a.id',
                'title', 'a.title',
                'status', 'a.status',
                'created', 'a.created',
            ];
        }

        parent::__construct($config);
    }

    protected function getListQuery(): QueryInterface
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true);

        $query->select('a.*')
            ->from($db->quoteName('#__regforms_tournaments', 'a'));

        // Count form definitions per tournament
        $subQuery = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
            ->where($db->quoteName('fd.tournament_id') . ' = ' . $db->quoteName('a.id'));
        $query->select('(' . $subQuery . ') AS form_count');

        // Count submissions per tournament
        $subQuery2 = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->where($db->quoteName('s.tournament_id') . ' = ' . $db->quoteName('a.id'));
        $query->select('(' . $subQuery2 . ') AS submission_count');

        // Filter by status; hidden tournaments only with "Show hidden tournaments" on (N29)
        $status = $this->getState('filter.status');
        if ($status) {
            $query->where($db->quoteName('a.status') . ' = ' . $db->quote($status));
        } elseif (!\Joomla\Component\Regforms\Administrator\Helper\RegformsHelper::showHidden()) {
            $query->where($db->quoteName('a.status') . ' != ' . $db->quote(\Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN));
        }

        // Filter by search
        $search = $this->getState('filter.search');
        if (!empty($search)) {
            $search = $db->quote('%' . $db->escape($search, true) . '%');
            $query->where($db->quoteName('a.title') . ' LIKE ' . $search);
        }

        // Ordering
        $orderCol = $this->state->get('list.ordering', 'a.created');
        $orderDir = $this->state->get('list.direction', 'DESC');
        $query->order($db->escape($orderCol) . ' ' . $db->escape($orderDir));

        return $query;
    }

    protected function populateState($ordering = 'a.created', $direction = 'DESC'): void
    {
        parent::populateState($ordering, $direction);
    }
}
