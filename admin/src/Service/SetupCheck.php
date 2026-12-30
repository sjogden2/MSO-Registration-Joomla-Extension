<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * What a tournament still misses before it opens (plan Phase 10, N51/A3; tech_docs/ADMIN.md "Setup check"). Warnings
 * only: nothing is refused. Each warning has a key made of codes (not ids), so an ignored warning stays ignored through
 * export, import and duplicate; a renamed form or question shows its warning again.
 */
final class SetupCheck
{
    private const REF_LABELS = [
        'teamNumberFieldId' => 'COM_REGFORMS_SETUP_REF_TEAM_NUMBER',
        'studentNameFieldId' => 'COM_REGFORMS_SETUP_REF_STUDENT_NAME',
        'studentEventsFieldId' => 'COM_REGFORMS_SETUP_REF_STUDENT_EVENTS',
    ];

    /**
     * The tournament's warnings in form-tree order. 'sentence' is a language key whose first argument is the form's
     * name ('form') and the rest 'args'; html() and line() put them together.
     *
     * @return list<array{key: string, form: string, sentence: string, args: list<string>, action: array{label: string, task: string}}>
     */
    public static function warnings(DatabaseInterface $db, int $tournamentId): array
    {
        $forms = self::treeOrder($db->setQuery($db->getQuery(true)
            ->select(['id', 'parent_form_id', 'relationship_type', 'title', 'code', 'team_field_id', 'schedule_config', 'sort_order'])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadObjectList() ?: []);
        if (!$forms) {
            return [];
        }
        $ids = array_map(fn ($f) => (int) $f->id, $forms);
        $fields = $db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'field_type', 'label', 'name', 'field_config'])
            ->from($db->quoteName('#__regforms_form_fields'))
            ->whereIn($db->quoteName('form_definition_id'), $ids)
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadObjectList() ?: [];
        $confirmed = array_map('intval', $db->setQuery($db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName('form_definition_id'))
            ->from($db->quoteName('#__regforms_email_templates'))
            ->whereIn($db->quoteName('form_definition_id'), $ids)
            ->where($db->quoteName('event') . ' = ' . $db->quote('on_submit'))
            ->where($db->quoteName('enabled') . ' = 1'))->loadColumn() ?: []);
        $byForm = [];
        foreach ($fields as $field) {
            $byForm[(int) $field->form_definition_id][] = $field;
        }

        $out = [];
        $edit = fn (object $form) => ['label' => Text::_('COM_REGFORMS_SETUP_EDIT_FORM'), 'task' => 'formdefinition.edit&id=' . (int) $form->id];
        foreach ($forms as $form) {
            $id = (int) $form->id;
            $own = $byForm[$id] ?? [];
            if (!$own) {
                $out[] = self::warning('questions:' . $form->code, $form, 'COM_REGFORMS_SETUP_NO_QUESTIONS', [], $edit($form));
            }
            if ($form->relationship_type === 'division') {
                if (!(int) $form->team_field_id) {
                    $out[] = self::warning('team-field:' . $form->code, $form, 'COM_REGFORMS_SETUP_NO_TEAM_FIELD', [], $edit($form));
                }
                if (!in_array($id, $confirmed, true)) {
                    $out[] = self::warning('confirmation:' . $form->code, $form, 'COM_REGFORMS_SETUP_NO_CONFIRMATION', [],
                        ['label' => Text::_('COM_REGFORMS_SETUP_ADD_EMAIL'), 'task' => 'emailtemplate.add&form_definition_id=' . $id]);
                }
            }
            if (FormRoles::hasSchedule($form->schedule_config)) {
                $config = json_decode((string) $form->schedule_config, true);
                $refs = is_array($config['fieldRefs'] ?? null) ? $config['fieldRefs'] : [];
                $missing = array_map([Text::class, '_'], array_values(array_filter(self::REF_LABELS, fn ($key) => !(int) ($refs[$key] ?? 0), ARRAY_FILTER_USE_KEY)));
                if ($missing) {
                    $out[] = self::warning('schedule-refs:' . $form->code, $form, 'COM_REGFORMS_SETUP_SCHEDULE_REFS', [self::listing($missing)], $edit($form));
                }
            }
            foreach ($own as $field) {
                if ($field->field_type !== 'SCHEDULE') {
                    continue;
                }
                $config = json_decode((string) $field->field_config, true);
                if (!is_array($config['timeslots'] ?? null) || !$config['timeslots']) {
                    $out[] = self::warning('timeslots:' . $form->code . ':' . $field->name, $form, 'COM_REGFORMS_SETUP_NO_TIMESLOTS', [(string) $field->label],
                        ['label' => Text::_('COM_REGFORMS_SETUP_EDIT_QUESTION'), 'task' => 'formfield.edit&id=' . (int) $field->id . '&form_definition_id=' . $id]);
                }
            }
        }

        return $out;
    }

    /** The tournament's stored setting and ignored keys: [on, ignored keys]. */
    public static function settings(DatabaseInterface $db, int $tournamentId): array
    {
        $row = $db->setQuery($db->getQuery(true)->select(['setup_check', 'setup_ignored'])
            ->from($db->quoteName('#__regforms_tournaments'))->where('id = ' . $tournamentId))->loadObject();

        return [$row ? (bool) (int) $row->setup_check : true, self::ignoredKeys($row->setup_ignored ?? null)];
    }

    /** Stored ignored keys (a JSON list) as a list of strings; anything else is none. */
    public static function ignoredKeys(?string $stored): array
    {
        $keys = json_decode((string) $stored, true);

        return is_array($keys) ? array_values(array_unique(array_filter($keys, fn ($k) => is_string($k) && self::validKey($k)))) : [];
    }

    public static function validKey(string $key): bool
    {
        return strlen($key) <= 255 && (bool) preg_match('/^[a-z-]+:[^\s]+$/', $key);
    }

    /** $warnings split by the ignored keys: [shown, ignored]. */
    public static function split(array $warnings, array $ignored): array
    {
        $shown = $hidden = [];
        foreach ($warnings as $w) {
            if (in_array($w['key'], $ignored, true)) {
                $hidden[] = $w;
            } else {
                $shown[] = $w;
            }
        }

        return [$shown, $hidden];
    }

    /** One line of text for a warning (dialogs, messages). */
    public static function line(array $warning): string
    {
        return vsprintf(Text::_($warning['sentence']), [$warning['form'], ...$warning['args']]);
    }

    /** The warning as HTML for the editor: the form's name in bold, everything escaped. */
    public static function html(array $warning): string
    {
        $e = fn (string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return vsprintf($e(Text::_($warning['sentence'])), ['<strong>' . $e($warning['form']) . '</strong>', ...array_map($e, $warning['args'])]);
    }

    /** Questions and email templates per form of the tournament: id => ['questions' => n, 'emails' => n]. */
    public static function counts(DatabaseInterface $db, int $tournamentId): array
    {
        $out = [];
        foreach ([['#__regforms_form_fields', 'questions'], ['#__regforms_email_templates', 'emails']] as [$table, $what]) {
            foreach ($db->setQuery($db->getQuery(true)
                ->select(['x.form_definition_id', 'COUNT(*) AS n'])
                ->from($db->quoteName($table, 'x'))
                ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON fd.id = x.form_definition_id')
                ->where('fd.tournament_id = :t')
                ->bind(':t', $tournamentId, ParameterType::INTEGER)
                ->group('x.form_definition_id'))->loadObjectList() ?: [] as $row) {
                $out[(int) $row->form_definition_id][$what] = (int) $row->n;
            }
        }

        return $out;
    }

    private static function warning(string $key, object $form, string $sentence, array $args, array $action): array
    {
        return ['key' => $key, 'form' => (string) $form->title, 'sentence' => $sentence, 'args' => $args, 'action' => $action];
    }

    private static function listing(array $items): string
    {
        return count($items) > 1 ? Text::sprintf('COM_REGFORMS_LIST_AND', implode(', ', array_slice($items, 0, -1)), end($items)) : $items[0];
    }

    /** Forms depth-first in the editor's tree order (each form followed by the forms attached to it). */
    private static function treeOrder(array $forms): array
    {
        $ids = array_map(fn ($f) => (int) $f->id, $forms);
        $children = [];
        foreach ($forms as $f) {
            $parent = (int) $f->parent_form_id;
            $children[$parent && in_array($parent, $ids, true) ? $parent : 0][] = $f;
        }
        $out = [];
        $walk = function (int $parent) use (&$walk, &$out, $children): void {
            foreach ($children[$parent] ?? [] as $f) {
                if (isset($out[(int) $f->id])) {
                    continue;
                }
                $out[(int) $f->id] = $f;
                $walk((int) $f->id);
            }
        };
        $walk(0);

        return array_values($out);
    }
}
