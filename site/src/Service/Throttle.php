<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * Fixed-window request counter stored in #__regforms_throttle.
 * Database-backed so it also limits clients that do not keep a session cookie.
 */
class Throttle
{
    public function __construct(private DatabaseInterface $db)
    {
    }

    /**
     * Whether ($bucket, $key) is over $limit in its current window, without counting a hit.
     *
     * @return int Seconds until the window resets when it is, 0 when it is not.
     */
    public function blocked(string $bucket, string $key, int $limit, int $windowSeconds): int
    {
        $db = $this->db;
        $window = (int) $windowSeconds;
        $row = $db->setQuery(
            $db->getQuery(true)
                ->select([
                    $db->quoteName('hits'),
                    'TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), ' . $db->quoteName('window_start') . ' + INTERVAL ' . $window . ' SECOND) AS retry_after',
                ])
                ->from($db->quoteName('#__regforms_throttle'))
                ->where($db->quoteName('bucket') . ' = ' . $db->quote($bucket))
                ->where($db->quoteName('ident') . ' = ' . $db->quote(hash('sha256', $key)))
                ->where($db->quoteName('window_start') . ' > UTC_TIMESTAMP() - INTERVAL ' . $window . ' SECOND')
        )->loadObject();

        return $row && (int) $row->hits > $limit ? max(1, (int) $row->retry_after) : 0;
    }

    /**
     * Count one hit for ($bucket, $key).
     *
     * @return int Seconds until the window resets if the limit is exceeded, 0 if the hit is allowed.
     */
    public function hit(string $bucket, string $key, int $limit, int $windowSeconds): int
    {
        $db = $this->db;
        $ident = hash('sha256', $key);
        $window = (int) $windowSeconds;

        $db->setQuery(
            'INSERT INTO ' . $db->quoteName('#__regforms_throttle')
            . ' (' . $db->quoteName('bucket') . ', ' . $db->quoteName('ident') . ', ' . $db->quoteName('hits') . ', ' . $db->quoteName('window_start') . ')'
            . ' VALUES (' . $db->quote($bucket) . ', ' . $db->quote($ident) . ', 1, UTC_TIMESTAMP())'
            . ' ON DUPLICATE KEY UPDATE'
            . ' ' . $db->quoteName('hits') . ' = IF(' . $db->quoteName('window_start') . ' <= UTC_TIMESTAMP() - INTERVAL ' . $window . ' SECOND, 1, ' . $db->quoteName('hits') . ' + 1),'
            . ' ' . $db->quoteName('window_start') . ' = IF(' . $db->quoteName('window_start') . ' <= UTC_TIMESTAMP() - INTERVAL ' . $window . ' SECOND, UTC_TIMESTAMP(), ' . $db->quoteName('window_start') . ')'
        )->execute();

        $row = $db->setQuery(
            $db->getQuery(true)
                ->select([
                    $db->quoteName('hits'),
                    'TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), ' . $db->quoteName('window_start') . ' + INTERVAL ' . $window . ' SECOND) AS retry_after',
                ])
                ->from($db->quoteName('#__regforms_throttle'))
                ->where($db->quoteName('bucket') . ' = ' . $db->quote($bucket))
                ->where($db->quoteName('ident') . ' = ' . $db->quote($ident))
        )->loadObject();

        // Occasionally purge rows from long-expired windows
        if (random_int(1, 100) === 1) {
            $db->setQuery(
                'DELETE FROM ' . $db->quoteName('#__regforms_throttle')
                . ' WHERE ' . $db->quoteName('window_start') . ' < UTC_TIMESTAMP() - INTERVAL 1 DAY'
            )->execute();
        }

        if ($row && (int) $row->hits > $limit) {
            return max(1, (int) $row->retry_after);
        }

        return 0;
    }
}
