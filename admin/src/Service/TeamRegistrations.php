<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\TeamKeys;
use Joomla\Component\Regforms\Site\Service\TeamList;
use Joomla\Database\DatabaseInterface;

/**
 * Which events each team has a student registered for, for the block-event counts in the form-definition
 * editor (plan Phase 4, U12). A team is the value of the schedule configuration's Team Number Field; a
 * student's events are the Student Events Field of an entry beneath that team's entry. Test entries count
 * only while the tournament is a draft (they are what there is then).
 */
final class TeamRegistrations
{
    /**
     * @return array{teams: object, testEntries: bool} teams: TeamList::key(team) => [event, …]
     * @throws \InvalidArgumentException with a message for the admin
     */
    public static function forForm(DatabaseInterface $db, int $formId, int $teamFieldId, int $eventsFieldId): array
    {
        $tournamentId = DefinitionSnapshot::tournamentOfForm($db, $formId);
        if (!$tournamentId) {
            throw new \InvalidArgumentException(Text::_('COM_REGFORMS_GONE_FORM'));
        }
        foreach (['COM_REGFORMS_FD_REF_TEAM_NUMBER' => $teamFieldId, 'COM_REGFORMS_FD_REF_STUDENT_EVENTS' => $eventsFieldId] as $label => $fieldId) {
            if (!$fieldId) {
                throw new \InvalidArgumentException(Text::sprintf('COM_REGFORMS_ERR_TEAMS_REF_NOT_SET', Text::_($label)));
            }
            if (DefinitionSnapshot::formOfField($db, $fieldId)[1] !== $tournamentId) {
                throw new \InvalidArgumentException(Text::sprintf('COM_REGFORMS_ERR_TEAMS_REF_OTHER', Text::_($label)));
            }
        }
        $draft = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('status'))->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . $tournamentId))->loadResult() === 'draft';

        $query = $db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('parent_submission_id')])
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId);
        if (!$draft) {
            $query->where($db->quoteName('is_test') . ' = 0');
        }
        $parentOf = array_map('intval', array_column($db->setQuery($query)->loadObjectList() ?: [], 'parent_submission_id', 'id'));

        $values = function (int $fieldId) use ($db, $parentOf): array {
            if (!$parentOf) {
                return [];
            }
            $rows = $db->setQuery($db->getQuery(true)
                ->select([$db->quoteName('submission_id'), $db->quoteName('value')])
                ->from($db->quoteName('#__regforms_submission_values'))
                ->where($db->quoteName('field_id') . ' = ' . $fieldId)
                ->where($db->quoteName('submission_id') . ' IN (' . implode(',', array_keys($parentOf)) . ')'))->loadObjectList() ?: [];

            return array_column($rows, 'value', 'submission_id');
        };
        $teamOf = $values($teamFieldId);
        $keys = new TeamKeys($db);
        $teams = [];
        foreach ($values($eventsFieldId) as $subId => $events) {
            // The nearest entry above (or the entry itself) that holds a team number
            for ($id = (int) $subId, $seen = 0; $id && !isset($teamOf[$id]) && $seen < 100; $id = $parentOf[$id] ?? 0, $seen++);
            $team = $keys->of($teamFieldId, (string) ($teamOf[$id] ?? ''));
            if ($team === '') {
                continue;
            }
            foreach (explode('|', (string) $events) as $event) {
                if (($event = trim($event)) !== '') {
                    $teams[TeamList::key($team)][$event] = true;
                }
            }
        }

        return ['teams' => (object) array_map('array_keys', $teams), 'testEntries' => $draft];
    }
}
