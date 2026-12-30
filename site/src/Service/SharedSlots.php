<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * Shared timeslots (plan Phase 13c, N42): schedule questions of several self-schedule forms that use one list of
 * timeslots and one length, and share each timeslot's places (a slot's capacity counts the picks of every question of
 * the group). Rules: tech_docs/DATABASE.md "Shared timeslots".
 *
 * Stored on every question of a group as `field_config.sharedWith` = the ids of the other questions. Each question
 * keeps its own copy of the shared parts (SHARED_KEYS), so every reader of a question's timeslots works unchanged; the
 * save of any one of them writes its copy to the others (plan()).
 *
 * A group takes questions of self-schedule forms with Single Timeslot Selection, one per division, all in one
 * tournament (the per-tournament lock serialises the capacity checks). The checks work on a snapshot (snapshot()):
 *   forms   form id => ['title' => string, 'parent' => int, 'relationship' => string, 'single' => bool]
 *   fields  field id => ['form' => int, 'label' => string, 'type' => string, 'config' => array]  (SCHEDULE questions)
 */
final class SharedSlots
{
    /** The parts of field_config the questions of a group share. */
    public const SHARED_KEYS = ['timeslots', 'length', 'timePreference'];

    /** Why the questions of a form cannot share timeslots (it has no schedule configuration with single selection). */
    public static function formProblem(string $formTitle): string
    {
        return 'Shared timeslots: "' . $formTitle . '" has no schedule configuration with Single Timeslot Selection, so its questions cannot share timeslots.';
    }

    /** The other questions a question's config lists (ids, unique, in order). */
    public static function of(array|string|null $config): array
    {
        $config = is_string($config) ? (json_decode($config, true) ?: []) : ($config ?? []);
        $ids = [];
        foreach (is_array($config['sharedWith'] ?? null) ? $config['sharedWith'] : [] as $id) {
            if (is_numeric($id) && (int) $id > 0 && !in_array((int) $id, $ids, true)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /** The question and the others its config lists: whose picks count against one timeslot's places. */
    public static function group(int $fieldId, array|string|null $config): array
    {
        return array_values(array_unique(array_merge([$fieldId], self::of($config))));
    }

    /** The shared parts of a config, normalised for comparing (timeslots as day / start / capacity, in order; length; Timeslot Use). */
    public static function shared(array $config): array
    {
        $slots = [];
        foreach (is_array($config['timeslots'] ?? null) ? $config['timeslots'] : [] as $ts) {
            if (is_array($ts)) {
                $slots[] = [trim((string) ($ts['day'] ?? '')), trim((string) ($ts['startTime'] ?? '')), (int) ($ts['capacity'] ?? 1)];
            }
        }

        return ['timeslots' => $slots, 'length' => (int) ($config['length'] ?? 0), 'timePreference' => ($config['timePreference'] ?? '') === 'cluster' ? 'cluster' : 'spread'];
    }

    /** A config's timeslots as stored picks name them ("Mon 09:00", or "09:00" without a day: ScheduleValidator::fullStartTime). */
    public static function times(array $config): array
    {
        $times = [];
        foreach (is_array($config['timeslots'] ?? null) ? $config['timeslots'] : [] as $ts) {
            if (is_array($ts)) {
                $day = $ts['day'] ?? '';
                $times[] = $day !== '' ? $day . ' ' . ($ts['startTime'] ?? '') : (string) ($ts['startTime'] ?? '');
            }
        }

        return $times;
    }

    public static function same(array $a, array $b): bool
    {
        return self::shared($a) === self::shared($b);
    }

    /** "Form — Question", as the admin reads a question of another form. */
    public static function name(int $fieldId, array $fields, array $forms): string
    {
        $f = $fields[$fieldId] ?? null;

        return $f === null ? 'question ' . $fieldId : ($forms[$f['form']]['title'] ?? '') . ' — ' . $f['label'];
    }

    /**
     * The forms the Schedule Solver solves together with $formId (plan Phase 13c step 2): it and every form with Single
     * Timeslot Selection a question of one shares its timeslots with, and so on, in the order of $forms. A form with no
     * shared question is alone.
     *
     * @return int[]
     */
    public static function run(int $formId, array $fields, array $forms): array
    {
        $run = [$formId => true];
        for ($queue = [$formId]; $queue;) {
            $form = array_shift($queue);
            foreach ($fields as $id => $f) {
                if ($f['form'] !== $form) continue;
                foreach (self::of($f['config']) as $other) {
                    $next = $fields[$other]['form'] ?? null;
                    if ($next !== null && !isset($run[$next]) && !empty($forms[$next]['single'])) {
                        $run[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
        }

        return array_values(array_filter(array_keys($forms), fn ($id) => isset($run[$id])));
    }

    /** The division above a form (itself for a division), or 0. */
    public static function division(int $formId, array $forms): int
    {
        $seen = [];
        for ($id = $formId; $id && isset($forms[$id]) && !isset($seen[$id]); $id = (int) $forms[$id]['parent']) {
            $seen[$id] = true;
            if (($forms[$id]['relationship'] ?? '') === 'division') {
                return $id;
            }
        }

        return 0;
    }

    /**
     * What is wrong with question $id (0 = a new question) of form $formId sharing its timeslots with $wanted. The same
     * words in the field editor (its picker offers only what passes) and on every save path.
     *
     * @param int[] $wanted the other questions of the group as posted
     * @return string[]
     */
    public static function problems(int $id, int $formId, array $wanted, array $fields, array $forms): array
    {
        $wanted = array_values(array_unique(array_filter(array_map('intval', $wanted), fn ($w) => $w > 0 && $w !== $id)));
        if (!$wanted) {
            return [];
        }
        $problems = [];
        $title = fn (int $form) => '"' . ($forms[$form]['title'] ?? '') . '"';
        if (empty($forms[$formId]['single'])) {
            $problems[] = self::formProblem((string) ($forms[$formId]['title'] ?? ''));
        }
        $divisions = [self::division($formId, $forms) => $id ? self::name($id, $fields, $forms) : 'this question'];
        $before = $id ? self::group($id, $fields[$id]['config'] ?? []) : [$id];
        foreach ($wanted as $w) {
            $f = $fields[$w] ?? null;
            if ($f === null || $f['type'] !== 'SCHEDULE') {
                $problems[] = 'Shared timeslots: question ' . $w . ' is not a schedule question of this tournament. Remove it from the list.';
                continue;
            }
            $name = '"' . self::name($w, $fields, $forms) . '"';
            if (empty($forms[$f['form']]['single'])) {
                $problems[] = 'Shared timeslots: ' . $name . ' is on a form without a schedule configuration with Single Timeslot Selection.';
            }
            $division = self::division($f['form'], $forms);
            if (isset($divisions[$division])) {
                $problems[] = 'Shared timeslots: ' . $name . ' and "' . $divisions[$division] . '" are in the same division ' . $title($division)
                    . '. Each division can share one question.';
            } else {
                $divisions[$division] = self::name($w, $fields, $forms);
            }
            // A question of another group joins only by leaving it first: its list is edited there
            $others = array_diff(self::group($w, $f['config']), $before, $wanted);
            if ($others) {
                $problems[] = 'Shared timeslots: ' . $name . ' already shares timeslots with "'
                    . implode('", "', array_map(fn ($o) => self::name($o, $fields, $forms), $others)) . '". Remove it from that list first.';
            }
        }

        return $problems;
    }

    /**
     * The other questions a save of question $id writes: id => their new field_config. $config is the saved question's
     * config; its `sharedWith` is the new group. Members get its shared parts and the list of the others; questions that
     * leave the group lose their list and keep their own copy of the timeslots.
     *
     * @return array<int, array>
     */
    public static function plan(int $id, array $config, array $fields): array
    {
        $after = self::group($id, $config);
        $before = isset($fields[$id]) ? self::group($id, $fields[$id]['config']) : [$id];
        $writes = [];
        foreach ($after as $m) {
            if ($m === $id || !isset($fields[$m])) {
                continue;
            }
            $c = $fields[$m]['config'];
            foreach (self::SHARED_KEYS as $key) {
                if (array_key_exists($key, $config)) {
                    $c[$key] = $config[$key];
                } else {
                    unset($c[$key]);
                }
            }
            $c['sharedWith'] = array_values(array_diff($after, [$m]));
            $writes[$m] = $c;
        }
        foreach (array_diff($before, $after) as $m) {
            if (isset($fields[$m])) {
                $writes[$m] = self::withoutFields($fields[$m]['config'], [$id]);
                unset($writes[$m]['sharedWith']);
            }
        }

        return $writes;
    }

    /** A config with $ids left out of its list (the key goes when the list is empty). */
    public static function withoutFields(array $config, array $ids): array
    {
        if (!array_key_exists('sharedWith', $config)) {
            return $config;
        }
        $left = array_values(array_diff(self::of($config), array_map('intval', $ids)));
        if ($left) {
            $config['sharedWith'] = $left;
        } else {
            unset($config['sharedWith']);
        }

        return $config;
    }

    /**
     * Point a config's list at the copies (Duplicate, import). A question with no copy is left out.
     *
     * @return array{0: array, 1: int} [config, how many were left out]
     */
    public static function remap(array $config, array $fieldIdMap): array
    {
        if (!array_key_exists('sharedWith', $config)) {
            return [$config, 0];
        }
        $ids = [];
        $lost = 0;
        foreach (self::of($config) as $old) {
            if (isset($fieldIdMap[$old])) {
                $ids[] = (int) $fieldIdMap[$old];
            } else {
                $lost++;
            }
        }
        if ($ids) {
            $config['sharedWith'] = $ids;
        } else {
            unset($config['sharedWith']);
        }

        return [$config, $lost];
    }

    /**
     * Every group of a tournament as stored: lists that agree both ways, the same shared parts, and problems(). For a
     * definition import (refused when one fails) and a form save (its questions' groups after the change).
     *
     * @param int[]|null $only check only the groups of these questions (null: all)
     * @return string[]
     */
    public static function consistency(array $fields, array $forms, ?array $only = null): array
    {
        $problems = [];
        foreach ($fields as $id => $f) {
            $others = self::of($f['config']);
            if (!$others || ($only !== null && !in_array($id, $only, true))) {
                continue;
            }
            $sorted = function (array $ids): array {
                sort($ids);
                return $ids;
            };
            $group = $sorted(self::group($id, $f['config']));
            foreach ($others as $o) {
                if (!isset($fields[$o])) {
                    continue;   // problems() names it
                }
                if ($sorted(self::group($o, $fields[$o]['config'])) !== $group) {
                    $problems[] = 'Shared timeslots: "' . self::name($id, $fields, $forms) . '" lists "' . self::name($o, $fields, $forms)
                        . '", whose own list does not match.';
                } elseif (!self::same($f['config'], $fields[$o]['config'])) {
                    $problems[] = 'Shared timeslots: "' . self::name($id, $fields, $forms) . '" and "' . self::name($o, $fields, $forms)
                        . '" share timeslots but their timeslots, length or Timeslot Use differ.';
                }
            }
            array_push($problems, ...self::problems($id, $f['form'], $others, $fields, $forms));
        }

        return array_values(array_unique($problems));
    }

    /**
     * A form save (its parent, relationship or schedule configuration as posted) may not break the groups of its
     * questions: only problems the change adds are returned, so a problem already stored does not block the save.
     *
     * @return string[]
     */
    public static function formChangeProblems(DatabaseInterface $db, int $tournamentId, int $formId, string $title, int $parent, string $relationship, mixed $scheduleConfig): array
    {
        if (!$formId) {
            return [];
        }
        ['forms' => $forms, 'fields' => $fields] = self::snapshot($db, $tournamentId);
        $mine = array_keys(array_filter($fields, fn ($f) => $f['form'] === $formId && self::of($f['config'])));
        if (!$mine) {
            return [];
        }
        $before = self::consistency($fields, $forms, $mine);
        $forms[$formId] = self::formRow($title, $parent, $relationship, $scheduleConfig);

        return array_values(array_diff(self::consistency($fields, $forms, $mine), $before));
    }

    /** The snapshot the checks read: the tournament's forms and SCHEDULE questions, each in the order the admin lists them. */
    public static function snapshot(DatabaseInterface $db, int $tournamentId): array
    {
        $forms = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'parent_form_id', 'title', 'relationship_type', 'schedule_config']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadObjectList() ?: [] as $f) {
            $forms[(int) $f->id] = self::formRow((string) $f->title, (int) $f->parent_form_id, (string) $f->relationship_type, $f->schedule_config);
        }
        $fields = [];
        if ($forms) {
            foreach ($db->setQuery($db->getQuery(true)
                ->select($db->quoteName(['id', 'form_definition_id', 'label', 'field_type', 'field_config']))
                ->from($db->quoteName('#__regforms_form_fields'))
                ->whereIn($db->quoteName('form_definition_id'), array_keys($forms))
                ->where($db->quoteName('field_type') . ' = ' . $db->quote('SCHEDULE'))
                ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadObjectList() ?: [] as $f) {
                $fields[(int) $f->id] = ['form' => (int) $f->form_definition_id, 'label' => (string) $f->label, 'type' => (string) $f->field_type,
                    'config' => json_decode((string) $f->field_config, true) ?: []];
            }
        }

        return ['forms' => $forms, 'fields' => $fields];
    }

    /** A form as the checks see it; $scheduleConfig as stored (JSON) or posted. */
    public static function formRow(string $title, int $parent, string $relationship, mixed $scheduleConfig): array
    {
        $config = is_string($scheduleConfig) ? json_decode($scheduleConfig, true) : (is_array($scheduleConfig) ? $scheduleConfig : null);

        return ['title' => $title, 'parent' => $parent, 'relationship' => $relationship,
            'single' => is_array($config) && $config !== [] && ($config['variant'] ?? 'single_select') === 'single_select'];
    }

    /** Write the planned configs (one UPDATE per question). */
    public static function write(DatabaseInterface $db, array $writes): void
    {
        foreach ($writes as $id => $config) {
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_form_fields'))
                ->set($db->quoteName('field_config') . ' = ' . $db->quote(json_encode($config)))
                ->where($db->quoteName('id') . ' = ' . (int) $id))->execute();
        }
    }

    /** Deleted questions ($ids) leave the lists of the questions that stay. */
    public static function forget(DatabaseInterface $db, int $tournamentId, array $ids): void
    {
        $ids = array_map('intval', $ids);
        $writes = [];
        foreach (self::snapshot($db, $tournamentId)['fields'] as $id => $f) {
            if (!in_array($id, $ids, true) && array_intersect(self::of($f['config']), $ids)) {
                $writes[$id] = self::withoutFields($f['config'], $ids);
            }
        }
        self::write($db, $writes);
    }
}
