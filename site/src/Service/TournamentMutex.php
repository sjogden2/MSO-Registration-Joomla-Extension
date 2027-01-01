<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Database\DatabaseInterface;

/**
 * One named database lock per tournament, held around every write that checks capacity first: public
 * submissions and edits (site FormModel) and the admin's Schedule Solver Apply. Taken before the transaction
 * starts, so the transaction's reads see every previously committed write (tech_docs/SECURITY.md, "Capacity").
 */
final class TournamentMutex
{
    /** The refusal when the lock is not free in time (a language key). */
    public const BUSY_KEY = 'COM_REGFORMS_BUSY';

    /** Run $fn while holding the tournament's lock; waits up to 15 s for it, then refuses with BUSY. */
    public static function run(DatabaseInterface $db, int $tournamentId, callable $fn): mixed
    {
        $lockName = $db->quote(self::name($db->getPrefix(), $tournamentId));

        if ((int) $db->setQuery('SELECT GET_LOCK(' . $lockName . ', 15)')->loadResult() !== 1) {
            throw new ValidationException(Text::_(self::BUSY_KEY));
        }

        try {
            return $fn();
        } finally {
            try {
                $db->setQuery('SELECT RELEASE_LOCK(' . $lockName . ')')->execute();
            } catch (\Throwable $e) {
                // Never mask the original exception; the lock is released with the connection anyway
                ErrorLog::error('RELEASE_LOCK failed for ' . $lockName, $e);
            }
        }
    }

    /** The lock's name (MariaDB limits names to 64 characters). */
    public static function name(string $prefix, int $tournamentId): string
    {
        return substr('regforms_' . $prefix . 't' . $tournamentId, 0, 64);
    }
}
