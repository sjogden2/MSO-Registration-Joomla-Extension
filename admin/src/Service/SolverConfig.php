<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Service\TeamList;

/**
 * The Schedule Solver's settings in a schedule configuration (`schedule_config.solverConfig`: teamCutoffs,
 * pairings, pairingRequiredEvents; tech_docs/DATABASE.md). The form-definition save refuses them with these
 * messages; media/js/form-definition-editor.js repeats the checks with the same wording before Save.
 * Team numbers stay text (they are entries' answers, which may not exist yet); event names are choices of the
 * Student Events Field, as for block events (ScheduleEvents).
 */
final class SolverConfig
{
    /**
     * What is wrong with $solverConfig. $options: the Student Events Field's choices, or null when the
     * configuration names no such field.
     *
     * @return string[]
     */
    public static function errors(array $solverConfig, ?array $options, string $eventsLabel): array
    {
        foreach (['teamCutoffs', 'pairings', 'pairingRequiredEvents'] as $key) {
            if (array_key_exists($key, $solverConfig) && !is_array($solverConfig[$key])) {
                return ['The solver settings are not valid (not lists).'];
            }
        }
        $errors = [];
        foreach (array_values(self::rows($solverConfig, 'teamCutoffs')) as $i => $row) {
            $what = 'Cutoff rule ' . ($i + 1);
            $max = trim((string) ($row['maxTeamNumber'] ?? ''));
            $time = trim((string) ($row['latestStartTime'] ?? ''));
            if ($max === '' || $time === '') {
                $errors[] = $what . ': enter both the highest team number and the latest start time.';
            } elseif (!ctype_digit($max) || (int) $max < 1) {
                $errors[] = $what . ': "' . $max . '" is not a team number (a whole number from 1).';
            } elseif (self::minutes($time) === null) {
                $errors[] = $what . ': "' . $time . '" is not a time (HH:MM).';
            }
        }
        foreach (array_values(self::rows($solverConfig, 'pairings')) as $i => $row) {
            $what = 'Pairing ' . ($i + 1);
            $a = trim((string) ($row['teamA'] ?? ''));
            $b = trim((string) ($row['teamB'] ?? ''));
            if ($a === '' || $b === '') {
                $errors[] = $what . ': enter both teams.';
            } elseif (TeamList::key($a) === TeamList::key($b)) {
                $errors[] = $what . ': a team cannot be paired with itself.';
            }
        }
        foreach (array_values($solverConfig['pairingRequiredEvents'] ?? []) as $name) {
            $error = ScheduleEvents::nameError(is_scalar($name) ? (string) $name : '', $options, $eventsLabel, 'Pairing-overlap events');
            if ($error !== null) {
                $errors[] = $error;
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
