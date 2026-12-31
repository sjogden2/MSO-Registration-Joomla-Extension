<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

/**
 * A hidden tournament is fully locked: nothing in it may be edited or deleted in the admin until its
 * status changes (tech_docs/SECURITY.md, "Tournament status"). Every admin write path checks it: the
 * tables in store()/delete() (lockError), the AJAX and raw-SQL tasks up front (assertEditable*).
 * tests/Unit/TournamentLockGateTest.php fails on a write task without the check.
 */
final class TournamentLock
{
    /** The refusal (admin language file). */
    public const MESSAGE_KEY = 'COM_REGFORMS_ERR_TOURNAMENT_HIDDEN';

    /** How a record of each kind reaches its tournament. */
    private const KINDS = [
        'form' => 'SELECT f.tournament_id FROM #__regforms_form_definitions f WHERE f.id = %d',
        'field' => 'SELECT f.tournament_id FROM #__regforms_form_fields ff JOIN #__regforms_form_definitions f ON f.id = ff.form_definition_id WHERE ff.id = %d',
        'template' => 'SELECT f.tournament_id FROM #__regforms_email_templates t JOIN #__regforms_form_definitions f ON f.id = t.form_definition_id WHERE t.id = %d',
        'submission' => 'SELECT s.tournament_id FROM #__regforms_submissions s WHERE s.id = %d',
    ];

    /** A record of each kind that is gone: what happened and what to do (admin language file). */
    private const GONE = ['form' => 'COM_REGFORMS_GONE_FORM', 'field' => 'COM_REGFORMS_GONE_QUESTION',
        'template' => 'COM_REGFORMS_GONE_TEMPLATE', 'submission' => 'COM_REGFORMS_GONE_ENTRY'];

    /**
     * @throws \RuntimeException when the tournament is hidden or does not exist
     */
    public static function assertEditable(DatabaseInterface $db, int $tournamentId): void
    {
        $status = self::status($db, $tournamentId);
        if ($status === null) {
            throw new \RuntimeException(Text::_('COM_REGFORMS_GONE_TOURNAMENT'));
        }
        if ($status === TournamentStatus::HIDDEN) {
            throw new \RuntimeException(Text::_(self::MESSAGE_KEY));
        }
    }

    /**
     * The same check for records of a tournament ($kind: form, field, template or submission).
     *
     * @throws \RuntimeException when one of them is in a hidden tournament or does not exist
     */
    public static function assertEditableFor(DatabaseInterface $db, string $kind, int ...$ids): void
    {
        foreach (array_unique($ids) as $id) {
            $tournamentId = self::tournamentOf($db, $kind, $id);
            if (!$tournamentId) {
                throw new \RuntimeException(Text::_(self::GONE[$kind]));
            }
            self::assertEditable($db, $tournamentId);
        }
    }

    /** For tables (setError + false): the lock message when one of the tournaments is hidden, else null. */
    public static function lockError(DatabaseInterface $db, int ...$tournamentIds): ?string
    {
        foreach (array_unique(array_filter($tournamentIds)) as $id) {
            if (self::status($db, $id) === TournamentStatus::HIDDEN) {
                return Text::_(self::MESSAGE_KEY);
            }
        }

        return null;
    }

    /** The tournament a record belongs to; 0 when the record does not exist. */
    public static function tournamentOf(DatabaseInterface $db, string $kind, int $id): int
    {
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException('Unknown record kind: ' . $kind);
        }

        return $id > 0 ? (int) $db->setQuery(sprintf(self::KINDS[$kind], $id))->loadResult() : 0;
    }

    private static function status(DatabaseInterface $db, int $tournamentId): ?string
    {
        $status = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('status'))
                ->from($db->quoteName('#__regforms_tournaments'))
                ->where($db->quoteName('id') . ' = ' . $tournamentId)
        )->loadResult();

        return $status === null ? null : (string) $status;
    }
}
