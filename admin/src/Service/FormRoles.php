<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

/**
 * The role a form plays in a tournament (plan Phase 10, N51; tech_docs/ADMIN.md "Form roles"): derived from the stored
 * relationship and schedule configuration, never stored. Presets are starting values for a new form; every combination
 * of relationship types stays possible, and a form whose shape matches no role shows its plain type.
 */
final class FormRoles
{
    public const LABELS = [
        'division' => 'Division',
        'students' => 'Students',
        'family' => 'Family form',
        'self_scheduling' => 'Self-scheduling',
        'sub_form' => 'Sub-form',
        'linked' => 'Linked form',
    ];

    /**
     * Presets offered in a form's Add menu: what the new form starts with. 'under' = the roles whose Add menu offers it.
     */
    public const PRESETS = [
        'students' => ['label' => 'Students', 'help' => 'A sub-form: the team adds one entry per student',
            'relationship_type' => 'sub_form', 'title' => 'Student', 'under' => ['division']],
        'self_scheduling' => ['label' => 'Self-scheduling form', 'help' => 'A linked form where the team picks its event times',
            'relationship_type' => 'linked', 'title' => 'Self-Scheduling', 'under' => ['division']],
        'family' => ['label' => 'Family form', 'help' => 'A linked form each student\'s family fills in',
            'relationship_type' => 'linked', 'title' => 'Family Form', 'under' => ['students']],
    ];

    /** The plain types every Add menu offers under "Other". */
    public const PLAIN = [
        'sub_form' => ['label' => 'Sub-form', 'help' => 'Entries filled in inside this form, as many as you allow'],
        'linked' => ['label' => 'Linked form', 'help' => 'A separate form, filled in on its own page after this one'],
    ];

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
