<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/**
 * The role a form plays in a tournament (plan Phase 10, N51; tech_docs/ADMIN.md "Form roles"): derived from the stored
 * relationship and schedule configuration, never stored. Presets are starting values for a new form; every combination
 * of relationship types stays possible, and a form whose shape matches no role shows its plain type.
 */
final class FormRoles
{
    /** Role => language key of its chip (also the plain types' names: division, sub_form, linked). */
    public const LABELS = [
        'division' => 'COM_REGFORMS_ROLE_DIVISION',
        'students' => 'COM_REGFORMS_ROLE_STUDENTS',
        'family' => 'COM_REGFORMS_ROLE_FAMILY',
        'self_scheduling' => 'COM_REGFORMS_ROLE_SELF_SCHEDULING',
        'sub_form' => 'COM_REGFORMS_ROLE_SUB_FORM',
        'linked' => 'COM_REGFORMS_ROLE_LINKED',
    ];

    /**
     * Presets offered in a form's Add menu: what the new form starts with (label, help and the new form's Name are
     * language keys). 'under' = the roles whose Add menu offers it.
     */
    public const PRESETS = [
        'students' => ['label' => 'COM_REGFORMS_PRESET_STUDENTS', 'help' => 'COM_REGFORMS_PRESET_STUDENTS_HELP',
            'relationship_type' => 'sub_form', 'title' => 'COM_REGFORMS_PRESET_STUDENTS_TITLE', 'under' => ['division']],
        'self_scheduling' => ['label' => 'COM_REGFORMS_PRESET_SELF_SCHEDULING', 'help' => 'COM_REGFORMS_PRESET_SELF_SCHEDULING_HELP',
            'relationship_type' => 'linked', 'title' => 'COM_REGFORMS_PRESET_SELF_SCHEDULING_TITLE', 'under' => ['division']],
        'family' => ['label' => 'COM_REGFORMS_PRESET_FAMILY', 'help' => 'COM_REGFORMS_PRESET_FAMILY_HELP',
            'relationship_type' => 'linked', 'title' => 'COM_REGFORMS_PRESET_FAMILY_TITLE', 'under' => ['students']],
    ];

    /** The plain types every Add menu offers under "Other" (language keys). */
    public const PLAIN = [
        'sub_form' => ['label' => 'COM_REGFORMS_ROLE_SUB_FORM', 'help' => 'COM_REGFORMS_PLAIN_SUB_FORM_HELP'],
        'linked' => ['label' => 'COM_REGFORMS_ROLE_LINKED', 'help' => 'COM_REGFORMS_PLAIN_LINKED_HELP'],
    ];

    /** The chip text of a role (or of a plain type). */
    public static function label(string $role): string
    {
        return isset(self::LABELS[$role]) ? Text::_(self::LABELS[$role]) : $role;
    }

    /** A stored schedule configuration that is set (the form editor's "Enable schedule configuration"). */
    public static function hasSchedule(mixed $config): bool
    {
        if (is_array($config) || is_object($config)) {
            return (array) $config !== [];
        }
        $raw = trim((string) $config);

        return $raw !== '' && $raw !== '{}' && $raw !== 'null' && $raw !== '[]';
    }

    /**
     * Role of every form: id => role key of LABELS.
     *
     * @param object[] $forms rows with id, parent_form_id, relationship_type, schedule_config
     */
    public static function of(array $forms): array
    {
        $byId = [];
        foreach ($forms as $f) {
            $byId[(int) $f->id] = $f;
        }
        $roles = [];
        $role = function (int $id) use (&$role, &$roles, $byId): string {
            if (isset($roles[$id])) {
                return $roles[$id];
            }
            $f = $byId[$id];
            $parent = (int) ($f->parent_form_id ?? 0);
            $roles[$id] = $f->relationship_type;   // guards a (corrupt) cycle while the parent's role is worked out
            $parentRole = $parent && isset($byId[$parent]) ? $role($parent) : null;

            return $roles[$id] = match (true) {
                $f->relationship_type === 'division' => 'division',
                $f->relationship_type === 'linked' && self::hasSchedule($f->schedule_config ?? null) => 'self_scheduling',
                $f->relationship_type === 'sub_form' && $parentRole === 'division' => 'students',
                $f->relationship_type === 'linked' && $parentRole === 'students' => 'family',
                $f->relationship_type === 'sub_form' => 'sub_form',
                default => 'linked',
            };
        };
        foreach (array_keys($byId) as $id) {
            $role($id);
        }

        return $roles;
    }

    /** The presets a form of role $role offers in its Add menu: preset key => PRESETS entry. */
    public static function presetsUnder(string $role): array
    {
        return array_filter(self::PRESETS, fn (array $p) => in_array($role, $p['under'], true));
    }
}
