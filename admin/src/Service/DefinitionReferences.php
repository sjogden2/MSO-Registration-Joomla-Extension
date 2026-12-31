<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\PairConfig;
use Joomla\Component\Regforms\Site\Service\SharedSlots;
use Joomla\Database\DatabaseInterface;

/**
 * What deleting a form (with the forms beneath it) or a field removes, and which references from the
 * rest of the tournament would break. References are by id (schedule field refs) or by code (email
 * placeholders, recipients); the schema enforces neither. Rules: tech_docs/ADMIN.md, "Deleting forms
 * and fields".
 */
class DefinitionReferences
{
    /** schedule_config.fieldRefs key => the language key of what the admin sees */
    public const SCHEDULE_REFS = [
        'teamNumberFieldId'    => 'COM_REGFORMS_REF_TEAM_NUMBER',
        'studentNameFieldId'   => 'COM_REGFORMS_REF_STUDENT_NAME',
        'studentEventsFieldId' => 'COM_REGFORMS_REF_STUDENT_EVENTS',
    ];

    public function __construct(private DefinitionSnapshot $def)
    {
    }

    /**
     * Deleting $formId: the forms that go (with their relationship), counts, and broken references.
     */
    public function formDeletion(int $formId, DatabaseInterface $db): array
    {
        $def = $this->def;
        $gone = $def->subtree($formId);
        $goneSet = array_flip($gone);
        $codes = array_map(fn ($id) => $def->forms[$id]->code, $gone);
        $subs = $db->setQuery($db->getQuery(true)
            ->select(['SUM(is_test = 0) AS live', 'SUM(is_test = 1) AS test'])
            ->from($db->quoteName('#__regforms_submissions'))
            ->where('form_definition_id IN (' . implode(',', $gone) . ')'))->loadObject();

        $references = [];
        // Schedule configurations of forms that stay, pointing at a field that goes
        $goneFields = [];
        foreach ($gone as $id) {
            $goneFields += $def->fields[$id];
        }
        foreach ($def->forms as $id => $form) {
            if (!isset($goneSet[$id])) {
                foreach (self::scheduleRefs($form, array_keys($goneFields)) as $label => $fieldId) {
                    $references[] = $this->scheduleReference($form, $label, $goneFields[$fieldId]);
                }
            }
        }
        // Email templates of forms that stay, naming a form that goes ([[code:field]], #list/#table/#each/#linkedFormURL)
        foreach ($def->templates as $tpl) {
            if (isset($goneSet[$tpl->form_definition_id])) {
                continue;
            }
            $found = [];
            foreach ($def->templateTokens($tpl) as $token) {
                if ($token['kind'] === 'block' && in_array($token['code'], $codes, true)) {
                    $found['[[#' . $token['block'] . ':' . $token['code'] . ']]'] = true;
                } elseif ($token['kind'] === 'simple' && str_contains($token['key'], ':')
                    && in_array(explode(':', $token['key'], 2)[0], $codes, true)) {
                    $found['[[' . $token['key'] . ']]'] = true;
                }
            }
            foreach (array_keys($found) as $what) {
                $references[] = ['where' => $def->templateLabel($tpl), 'what' => $what];
            }
        }

        // Questions that stay and share their timeslots with one that goes (Phase 13c)
        array_push($references, ...self::sharedReferences($db, $def->tournamentId, array_keys($goneFields)));

        // Show rules (#6) of questions that stay, depending on a question that goes: the delete is refused
        $check = DependencyCheck::load($db, $def->tournamentId);
        $refusals = DependencyCheck::deleteRefusals($db, $def->tournamentId, $check->fieldsOfForms($gone));

        return [
            'refusals'   => $refusals,
            'title'      => $def->forms[$formId]->title,
            'forms'      => array_map(fn ($id) => ['title' => $def->forms[$id]->title, 'code' => $def->forms[$id]->code,
                'relationship' => $def->forms[$id]->relationship_type], $gone),
            'counts'     => [
                'forms'           => count($gone),
                'fields'          => count($goneFields),
                'templates'       => count(array_filter($def->templates, fn ($t) => isset($goneSet[$t->form_definition_id]))),
                'submissions'     => (int) ($subs->live ?? 0),
                'testSubmissions' => (int) ($subs->test ?? 0),
            ],
            'references' => $references,
        ];
    }

    /**
     * References that break when $fieldId is deleted: schedule refs, and placeholders and recipients
     * that resolve to it (DefinitionSnapshot resolution rules: a bare code resolves to the nearest form
     * on the path that has a field with that code).
     */
    public function fieldDeletion(int $fieldId, ?DatabaseInterface $db = null): array
    {
        $def = $this->def;
        $formId = 0;
        foreach ($def->fields as $fid => $fields) {
            if (isset($fields[$fieldId])) {
                $formId = $fid;
            }
        }
        if (!$formId) {
            return [];
        }
        $field = $def->fields[$formId][$fieldId];
        $code = $field->name;
        $prefixed = $def->forms[$formId]->code . ':' . $code;
        $resolvesHere = fn (int $tplForm, ?string $each) => ($def->formsWithField($def->resolutionPath($tplForm, $each), $code)[0] ?? 0) === $formId;

        $references = [];
        foreach ($def->forms as $form) {
            foreach (self::scheduleRefs($form, [$fieldId]) as $label => $unused) {
                $references[] = $this->scheduleReference($form, $label, $field);
            }
            if ((int) ($form->team_field_id ?? 0) === $fieldId) {
                $references[] = ['where' => Text::sprintf('COM_REGFORMS_REF_SETTINGS_OF', $form->title), 'what' => Text::_('COM_REGFORMS_REF_TEAM_FIELD')];
            }
            if (in_array($fieldId, PairConfig::of($form->schedule_config ? (json_decode((string) $form->schedule_config, true) ?: []) : [])['fieldIds'], true)) {
                $references[] = ['where' => Text::sprintf('COM_REGFORMS_REF_SCHEDULE_OF', $form->title), 'what' => Text::_('COM_REGFORMS_REF_PAIRED')];
            }
        }
        if ($db !== null) {
            array_push($references, ...self::sharedReferences($db, $def->tournamentId, [$fieldId]));
        }
        foreach ($def->templates as $tpl) {
            $found = [];
            foreach ($def->templateTokens($tpl) as $token) {
                if ($token['kind'] !== 'simple') {
                    continue;
                }
                // [[code.column]] of a multi-column question is its placeholder too (Phase 13b)
                $base = explode('.', $token['key'], 2)[0];
                if ($base === $prefixed) {
                    $found['[[' . $token['key'] . ']]'] = true;
                } elseif ($base === $code && $resolvesHere($tpl->form_definition_id, $token['each'])) {
                    $found[$token['each'] !== null ? Text::sprintf('COM_REGFORMS_REF_INSIDE_EACH', '[[' . $token['key'] . ']]', '[[#each:' . $token['each'] . ']]') : '[[' . $token['key'] . ']]'] = true;
                }
            }
            foreach ($def->recipients($tpl) as $recipient) {
                if ($recipient['field_id'] === $fieldId) {
                    $found[Text::sprintf('COM_REGFORMS_REF_RECIPIENT', $code)] = true;
                }
            }
            foreach (array_keys($found) as $what) {
                $references[] = ['where' => $def->templateLabel($tpl), 'what' => $what];
            }
        }

        return $references;
    }

    /** Questions that stay and share their timeslots with one of $goneIds: they keep the timeslots and count their places alone. */
    private static function sharedReferences(DatabaseInterface $db, int $tournamentId, array $goneIds): array
    {
        ['forms' => $forms, 'fields' => $fields] = SharedSlots::snapshot($db, $tournamentId);
        $references = [];
        foreach ($fields as $id => $f) {
            if (!in_array($id, $goneIds, true) && array_intersect(SharedSlots::of($f['config']), $goneIds)) {
                $references[] = ['where' => Text::sprintf('COM_REGFORMS_REF_QUESTION', SharedSlots::name($id, $fields, $forms)), 'what' => Text::_('COM_REGFORMS_REF_SHARED')];
            }
        }

        return $references;
    }

    /** [label => field id] of $form's schedule field refs that point at one of $fieldIds. */
    public static function scheduleRefs(object $form, array $fieldIds): array
    {
        $refs = (json_decode($form->schedule_config ?? '', true) ?: [])['fieldRefs'] ?? [];
        $hits = [];
        foreach (self::SCHEDULE_REFS as $key => $label) {
            if (in_array((int) ($refs[$key] ?? 0), $fieldIds, true)) {
                $hits[Text::_($label)] = (int) $refs[$key];
            }
        }

        return $hits;
    }

    private function scheduleReference(object $form, string $label, object $field): array
    {
        return ['where' => Text::sprintf('COM_REGFORMS_REF_SCHEDULE_OF', $form->title),
            'what' => $label . ' → ' . $field->label . ' (' . $this->def->forms[$field->form_definition_id]->title . ')'];
    }
}
