<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * A hidden tournament is fully locked: nothing in it may be edited or deleted in the admin until its
 * status changes (tech_docs/SECURITY.md, "Tournament status"). Admin write endpoints call
 * assertEditable() before they change anything.
 */
final class TournamentLock
{
    /**
     * @throws \RuntimeException when the tournament is hidden or does not exist
     */
    public static function assertEditable(DatabaseInterface $db, int $tournamentId): void
    {
        $status = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('status'))
                ->from($db->quoteName('#__regforms_tournaments'))
                ->where($db->quoteName('id') . ' = ' . $tournamentId)
        )->loadResult();

        if ($status === null) {
            throw new \RuntimeException('Tournament not found.');
        }
        if ($status === TournamentStatus::HIDDEN) {
            throw new \RuntimeException('This tournament is hidden, so nothing in it can be changed or deleted. Change its status first.');
        }
    }
}
