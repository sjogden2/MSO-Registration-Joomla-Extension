<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * What deleting a form (with the forms beneath it) or a field removes, and which references from the
 * rest of the tournament would break. References are by id (schedule field refs) or by code (email
 * placeholders, recipients); the schema enforces neither. Rules: tech_docs/ADMIN.md, "Deleting forms
 * and fields".
 */
class DefinitionReferences
{
    /** schedule_config.fieldRefs key => what the admin sees */
    private const SCHEDULE_REFS = [
        'teamNumberFieldId'    => 'Team number field',
        'studentNameFieldId'   => 'Student name field',
        'studentEventsFieldId' => 'Student events field',
    ];

    /** @var array<int, object> forms of the tournament by id */
    private array $forms = [];

    /** @var array<int, array<int, object>> fields by form id */
    private array $fields = [];

    /** @var object[] email templates of the tournament */
    private array $templates = [];

    public function __construct(private DatabaseInterface $db, private int $tournamentId)
    {
        $db = $this->db;
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'parent_form_id', 'title', 'code', 'relationship_type', 'schedule_config'])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
            ->order(['sort_order', 'id']))->loadObjectList() ?: [] as $form) {
            $this->forms[(int) $form->id] = $form;
            $this->fields[(int) $form->id] = [];
        }
        if (!$this->forms) {
            return;
        }
        $ids = implode(',', array_keys($this->forms));
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'name', 'label'])
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . " IN ($ids)"))->loadObjectList() ?: [] as $field) {
            $this->fields[(int) $field->form_definition_id][(int) $field->id] = $field;
        }
        $this->templates = $db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'subject', 'body', 'recipient_fields'])
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('form_definition_id') . " IN ($ids)")
            ->order('id'))->loadObjectList() ?: [];
    }

    /** The tournament of a form, or 0. */
    public static function tournamentOfForm(DatabaseInterface $db, int $formId): int
    {
        return (int) $db->setQuery($db->getQuery(true)
            ->select('tournament_id')->from($db->quoteName('#__regforms_form_definitions'))
            ->where('id = ' . $formId))->loadResult();
    }

    /** The form and tournament of a field, or [0, 0]. */
    public static function formOfField(DatabaseInterface $db, int $fieldId): array
    {
        $row = $db->setQuery($db->getQuery(true)
            ->select(['ff.form_definition_id', 'fd.tournament_id'])
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON fd.id = ff.form_definition_id')
            ->where('ff.id = ' . $fieldId))->loadObject();

        return $row ? [(int) $row->form_definition_id, (int) $row->tournament_id] : [0, 0];
    }

    /** $formId and every form beneath it, parents before children. */
    public function subtree(int $formId): array
    {
        $ids = [$formId];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($this->forms as $id => $form) {
                if ((int) $form->parent_form_id === $ids[$i]) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * Deleting $formId: the forms that go (with their relationship), counts, and broken references.
     */
    public function formDeletion(int $formId): array
    {
        $gone = $this->subtree($formId);
        $goneSet = array_flip($gone);
        $codes = array_map(fn ($id) => $this->forms[$id]->code, $gone);
        $ids = implode(',', $gone);
        $db = $this->db;
        $subs = $db->setQuery($db->getQuery(true)
            ->select(['SUM(is_test = 0) AS live', 'SUM(is_test = 1) AS test'])
            ->from($db->quoteName('#__regforms_submissions'))
            ->where("form_definition_id IN ($ids)"))->loadObject();

        $references = [];
        // Schedule configurations of forms that stay, pointing at a field that goes
        $goneFields = [];
        foreach ($gone as $id) {
            $goneFields += $this->fields[$id];
        }
        foreach ($this->forms as $id => $form) {
            if (!isset($goneSet[$id])) {
                foreach ($this->scheduleRefs($form, array_keys($goneFields)) as $label => $fieldId) {
                    $references[] = $this->scheduleReference($form, $label, $goneFields[$fieldId]);
                }
            }
        }
        // Email templates of forms that stay, naming a form that goes ([[code:field]], #list/#table/#each/#linkedFormURL)
        foreach ($this->templates as $tpl) {
            if (isset($goneSet[(int) $tpl->form_definition_id])) {
                continue;
            }
            foreach ($this->tokens($tpl) as $token) {
                if (preg_match('/^(?:#(?:list|table|each|linkedFormURL):)?([^:#\/]+)(?::|$)/', $token, $m)
                    && (str_starts_with($token, '#') || str_contains($token, ':')) && in_array($m[1], $codes, true)) {
                    $references[] = $this->templateReference($tpl, '[[' . $token . ']]');
                }
            }
        }

        return [
            'title'      => $this->forms[$formId]->title,
            'forms'      => array_map(fn ($id) => ['title' => $this->forms[$id]->title, 'code' => $this->forms[$id]->code,
                'relationship' => $this->forms[$id]->relationship_type], $gone),
            'counts'     => [
                'forms'           => count($gone),
                'fields'          => count($goneFields),
                'templates'       => count(array_filter($this->templates, fn ($t) => isset($goneSet[(int) $t->form_definition_id]))),
                'submissions'     => (int) ($subs->live ?? 0),
                'testSubmissions' => (int) ($subs->test ?? 0),
            ],
            'references' => $references,
        ];
    }

    /**
     * References that break when $fieldId is deleted: schedule refs, placeholders and recipients that
     * resolve to it. A bare code resolves to the nearest form up the chain that has a field with that
     * code, so a template only loses it if no form between the template's form and the field's form
     * has a field of the same code.
     */
    public function fieldDeletion(int $fieldId): array
    {
        $formId = 0;
        foreach ($this->fields as $fid => $fields) {
            if (isset($fields[$fieldId])) {
                $formId = $fid;
            }
        }
        if (!$formId) {
            return [];
        }
        $field = $this->fields[$formId][$fieldId];
        $code = $field->name;
        $prefixed = $this->forms[$formId]->code . ':' . $code;
        $parentId = (int) $this->forms[$formId]->parent_form_id;

        $references = [];
        foreach ($this->forms as $form) {
            foreach ($this->scheduleRefs($form, [$fieldId]) as $label => $unused) {
                $references[] = $this->scheduleReference($form, $label, $field);
            }
        }
        foreach ($this->templates as $tpl) {
            $tplForm = (int) $tpl->form_definition_id;
            $bareResolves = $this->resolvesTo($tplForm, $code) === $formId;
            $found = [];
            foreach ($this->tokens($tpl) as $token) {
                if ($token === $prefixed || ($token === $code && $bareResolves)) {
                    $found['[[' . $token . ']]'] = true;
                }
            }
            // [[code]] inside [[#each:<form code>]] … [[/each]] in the parent's templates
            if ($tplForm === $parentId) {
                $each = '[[#each:' . $this->forms[$formId]->code . ']]';
                if (preg_match_all('/\[\[\s*#each:\s*' . preg_quote($this->forms[$formId]->code, '/') . '\s*\]\](.*?)\[\[\s*\/each\s*\]\]/s', $tpl->body ?? '', $blocks)) {
                    foreach ($blocks[1] as $inner) {
                        if (preg_match('/\[\[\s*' . preg_quote($code, '/') . '\s*\]\]/', $inner)) {
                            $found['[[' . $code . ']] inside ' . $each] = true;
                        }
                    }
                }
            }
            foreach (json_decode($tpl->recipient_fields ?? '', true) ?: [] as $recipient) {
                $name = (string) ($recipient['field_name'] ?? '');
                if ($name === $prefixed || ($name === $code && $bareResolves)) {
                    $found['recipient "' . $name . '"'] = true;
                }
            }
            foreach (array_keys($found) as $what) {
                $references[] = $this->templateReference($tpl, $what);
            }
        }

        return $references;
    }

    /** Placeholder tokens in a template's subject and body, trimmed, in order, each once. */
    private function tokens(object $tpl): array
    {
        preg_match_all('/\[\[\s*([^\]]+?)\s*\]\]/', ($tpl->subject ?? '') . "\n" . ($tpl->body ?? ''), $m);

        return array_values(array_unique($m[1]));
    }

    /** The form a bare field code in a template of $formId resolves to (nearest up the chain), or 0. */
    private function resolvesTo(int $formId, string $code): int
    {
        for ($id = $formId; $id && isset($this->forms[$id]); $id = (int) $this->forms[$id]->parent_form_id) {
            foreach ($this->fields[$id] as $field) {
                if ($field->name === $code) {
                    return $id;
                }
            }
        }

        return 0;
    }

    /** [label => field id] of $form's schedule field refs that point at one of $fieldIds. */
    private function scheduleRefs(object $form, array $fieldIds): array
    {
        $refs = (json_decode($form->schedule_config ?? '', true) ?: [])['fieldRefs'] ?? [];
        $hits = [];
        foreach (self::SCHEDULE_REFS as $key => $label) {
            if (in_array((int) ($refs[$key] ?? 0), $fieldIds, true)) {
                $hits[$label] = (int) $refs[$key];
            }
        }

        return $hits;
    }

    private function scheduleReference(object $form, string $label, object $field): array
    {
        return ['where' => 'schedule configuration of "' . $form->title . '"',
            'what' => $label . ' → ' . $field->label . ' (' . $this->forms[(int) $field->form_definition_id]->title . ')'];
    }

    private function templateReference(object $tpl, string $what): array
    {
        return ['where' => 'email template "' . $tpl->subject . '" of "' . $this->forms[(int) $tpl->form_definition_id]->title . '"', 'what' => $what];
    }
}
