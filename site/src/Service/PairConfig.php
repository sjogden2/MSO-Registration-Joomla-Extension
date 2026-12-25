<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * The pair settings of a self-schedule form (plan Phase 13a, N46/N47): `schedule_config.pairing`.
 *
 *   pairs            [{main, alternate}]  team numbers as typed (text: the teams may not have registered yet)
 *   fieldIds         the form's SCHEDULE questions the pair rule applies to (one per event phase)
 *   allow            {overlapAfter, apartAfter, overlapBefore}  the combinations of times PairRule allows
 *   closerElsewhere  prefer closer start times in the other self-schedule events too (the solver)
 *   coachesMayBreak  the public page lets a coach pick a time that breaks the rule, with a warning
 *
 * It replaces `solverConfig.pairings` and `solverConfig.pairingRequiredEvents` (1.59.0): migrateDatabase() converts
 * stored configurations on an update and for older definition files. Rules: tech_docs/DATABASE.md "Pair settings".
 */
final class PairConfig
{
    /** The settings of a schedule configuration, normalised (a missing block is: no pairs, today's allow, both settings on). */
    public static function of(array $scheduleConfig): array
    {
        $raw = is_array($scheduleConfig['pairing'] ?? null) ? $scheduleConfig['pairing'] : [];
        $pairs = [];
        foreach (is_array($raw['pairs'] ?? null) ? $raw['pairs'] : [] as $p) {
            if (is_array($p)) {
                $pairs[] = ['main' => trim((string) ($p['main'] ?? '')), 'alternate' => trim((string) ($p['alternate'] ?? ''))];
            }
        }
        $ids = [];
        foreach (is_array($raw['fieldIds'] ?? null) ? $raw['fieldIds'] : [] as $id) {
            if (is_numeric($id) && (int) $id > 0 && !in_array((int) $id, $ids, true)) {
                $ids[] = (int) $id;
            }
        }

        return [
            'pairs' => $pairs,
            'fieldIds' => $ids,
            'allow' => PairRule::allow($raw['allow'] ?? null),
            'closerElsewhere' => !array_key_exists('closerElsewhere', $raw) || !empty($raw['closerElsewhere']),
            'coachesMayBreak' => !array_key_exists('coachesMayBreak', $raw) || !empty($raw['coachesMayBreak']),
        ];
    }

    /**
     * What is wrong with the settings as posted. $questions: the form's SCHEDULE questions, id => label. The editor
     * (media/js/form-definition-editor.js) repeats these checks with the same wording.
     *
     * @return string[]
     */
    public static function errors(array $pairing, array $questions): array
    {
        foreach (['pairs', 'fieldIds'] as $key) {
            if (array_key_exists($key, $pairing) && !is_array($pairing[$key])) {
                return ['The pair settings are not valid (not lists).'];
            }
        }
        $errors = [];
        $pairs = self::of(['pairing' => $pairing])['pairs'];
        foreach ($pairs as $i => $p) {
            $what = 'Pair ' . ($i + 1);
            if ($p['main'] === '' || $p['alternate'] === '') {
                $errors[] = $what . ': enter both teams.';
            } elseif (TeamList::key($p['main']) === TeamList::key($p['alternate'])) {
                $errors[] = $what . ': a team cannot be paired with itself.';
            }
        }
        $ids = [];
        foreach (is_array($pairing['fieldIds'] ?? null) ? $pairing['fieldIds'] : [] as $id) {
            $id = is_numeric($id) ? (int) $id : 0;
            $ids[] = $id;
            if (!isset($questions[$id])) {
                $errors[] = 'Paired events: question ' . $id . ' is not a schedule question of this form.';
            }
        }
        if ($pairs && $ids && PairRule::noneAllowed(PairRule::allow($pairing['allow'] ?? null))) {
            $errors[] = 'Paired events: tick at least one allowed combination of times.';
        }

        return $errors;
    }

    /**
     * A schedule configuration with the pre-1.59.0 pairing settings (solverConfig.pairings and pairingRequiredEvents)
     * converted: teamA/teamB -> main/alternate, event names -> the form's SCHEDULE questions with that full name,
     * allow = overlap in either order (the rule that was). Nothing changes when there is nothing to convert.
     *
     * @param array<string, int[]> $questionsByName SCHEDULE question ids by full name
     * @return array{0: array, 1: bool, 2: string[]} [configuration, changed, names that match no question]
     */
    public static function migrateConfig(array $config, array $questionsByName): array
    {
        $solver = is_array($config['solverConfig'] ?? null) ? $config['solverConfig'] : [];
        if (!array_key_exists('pairings', $solver) && !array_key_exists('pairingRequiredEvents', $solver)) {
            return [$config, false, []];
        }
        $dropped = [];
        if (!array_key_exists('pairing', $config)) {
            $pairs = [];
            foreach (is_array($solver['pairings'] ?? null) ? $solver['pairings'] : [] as $p) {
                if (is_array($p) && trim((string) ($p['teamA'] ?? '')) !== '' && trim((string) ($p['teamB'] ?? '')) !== '') {
                    $pairs[] = ['main' => trim((string) $p['teamA']), 'alternate' => trim((string) $p['teamB'])];
                }
            }
            $ids = [];
            foreach (is_array($solver['pairingRequiredEvents'] ?? null) ? $solver['pairingRequiredEvents'] : [] as $name) {
                $name = is_scalar($name) ? trim((string) $name) : '';
                if ($name === '') {
                    continue;
                }
                if (empty($questionsByName[$name])) {
                    $dropped[] = $name;
                } else {
                    array_push($ids, ...$questionsByName[$name]);
                }
            }
            if ($pairs || $ids) {
                $config['pairing'] = ['pairs' => $pairs, 'fieldIds' => array_values(array_unique($ids)), 'allow' => PairRule::DEFAULT_ALLOW,
                    'closerElsewhere' => true, 'coachesMayBreak' => true];
            }
        }
        unset($solver['pairings'], $solver['pairingRequiredEvents']);
        if ($solver) {
            $config['solverConfig'] = $solver;
        } else {
            unset($config['solverConfig']);
        }

        return [$config, true, $dropped];
    }

    /**
     * The stored schedule configurations converted (migrateConfig), of one tournament or all.
     * Safe to repeat. @return array{converted: int, dropped: string[]} forms changed; a line per form that lost event names
     */
    public static function migrateDatabase(DatabaseInterface $db, ?int $tournamentId = null): array
    {
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'schedule_config']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('schedule_config') . ' IS NOT NULL');
        if ($tournamentId !== null) {
            $query->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId);
        }
        $converted = 0;
        $lines = [];
        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $form) {
            $config = json_decode((string) $form->schedule_config, true);
            if (!is_array($config) || !is_array($config['solverConfig'] ?? null)
                || (!array_key_exists('pairings', $config['solverConfig']) && !array_key_exists('pairingRequiredEvents', $config['solverConfig']))) {
                continue;
            }
            $byName = [];
            foreach ($db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'field_config']))
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $form->id)
                ->where($db->quoteName('field_type') . ' = ' . $db->quote('SCHEDULE'))
                ->order($db->quoteName('id')))->loadObjectList() ?: [] as $f) {
                $name = trim((string) ((json_decode((string) $f->field_config, true) ?: [])['fullName'] ?? ''));
                if ($name !== '') {
                    $byName[$name][] = (int) $f->id;
                }
            }
            [$new, $changed, $dropped] = self::migrateConfig($config, $byName);
            if (!$changed) {
                continue;
            }
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_form_definitions'))
                ->set($db->quoteName('schedule_config') . ' = ' . $db->quote(json_encode($new)))
                ->where($db->quoteName('id') . ' = ' . (int) $form->id))->execute();
            $converted++;
            if ($dropped) {
                $lines[] = 'Form "' . $form->title . '": the pairing-overlap event(s) "' . implode('", "', $dropped)
                    . '" have no schedule question, so they were left out of the paired events. Tick the right questions in the form\'s settings.';
            }
        }

        return ['converted' => $converted, 'dropped' => $lines];
    }

    /**
     * Point the paired questions at the copies of a duplicated or imported form (old id => new id). A question with no
     * copy is dropped. @return array{0: array, 1: int} [configuration, questions dropped]
     */
    public static function remapFieldIds(array $config, array $fieldIdMap): array
    {
        if (!is_array($config['pairing']['fieldIds'] ?? null)) {
            return [$config, 0];
        }
        $ids = [];
        $lost = 0;
        foreach ($config['pairing']['fieldIds'] as $old) {
            if (isset($fieldIdMap[(int) $old])) {
                $ids[] = (int) $fieldIdMap[(int) $old];
            } else {
                $lost++;
            }
        }
        $config['pairing']['fieldIds'] = $ids;

        return [$config, $lost];
    }

    /** The paired questions without $fieldId (it was deleted, or is no schedule question any more). */
    public static function withoutField(array $config, int $fieldId): array
    {
        if (is_array($config['pairing']['fieldIds'] ?? null)) {
            $config['pairing']['fieldIds'] = array_values(array_filter($config['pairing']['fieldIds'], fn ($id) => (int) $id !== $fieldId));
        }

        return $config;
    }
}
