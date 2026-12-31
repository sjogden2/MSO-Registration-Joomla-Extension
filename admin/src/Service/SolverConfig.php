<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;
use Joomla\CMS\Language\Text;

/**
 * The Schedule Solver's team-number cutoffs in a schedule configuration (`schedule_config.solverConfig.teamCutoffs`;
 * tech_docs/DATABASE.md). The form-definition save refuses them with these messages; media/js/form-definition-editor.js
 * repeats the checks with the same wording before Save. Pairs of teams moved to PairConfig (`schedule_config.pairing`).
 * Messages: the admin language file (Text). Team numbers stay text-like numbers here: a cutoff is "up to team N".
 */
final class SolverConfig
{
    /** The messages media/js/form-definition-editor.js repeats before Save. */
    public const SCRIPT_KEYS = ['COM_REGFORMS_CUTOFF_RULE_N', 'COM_REGFORMS_ERR_CUTOFF_INCOMPLETE', 'COM_REGFORMS_ERR_CUTOFF_TEAM', 'COM_REGFORMS_ERR_CUTOFF_TIME'];

    /**
     * What is wrong with $solverConfig.
     *
     * @return string[]
     */
    public static function errors(array $solverConfig): array
    {
        if (array_key_exists('teamCutoffs', $solverConfig) && !is_array($solverConfig['teamCutoffs'])) {
            return [Text::_('COM_REGFORMS_ERR_SOLVER_SETTINGS')];
        }
        $errors = [];
        foreach (array_values(self::rows($solverConfig, 'teamCutoffs')) as $i => $row) {
            $what = Text::sprintf('COM_REGFORMS_CUTOFF_RULE_N', $i + 1);
            $max = trim((string) ($row['maxTeamNumber'] ?? ''));
            $time = trim((string) ($row['latestStartTime'] ?? ''));
            if ($max === '' || $time === '') {
                $errors[] = Text::sprintf('COM_REGFORMS_ERR_CUTOFF_INCOMPLETE', $what);
            } elseif (!ctype_digit($max) || (int) $max < 1) {
                $errors[] = Text::sprintf('COM_REGFORMS_ERR_CUTOFF_TEAM', $what, $max);
            } elseif (self::minutes($time) === null) {
                $errors[] = Text::sprintf('COM_REGFORMS_ERR_CUTOFF_TIME', $what, $time);
            }
        }

        return $errors;
    }

    /** "HH:MM" as minutes after midnight, or null. */
    public static function minutes(string $time): ?int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    private static function rows(array $solverConfig, string $key): array
    {
        $rows = $solverConfig[$key] ?? [];

        return is_array($rows) ? array_filter($rows, 'is_array') : [];
    }
}
