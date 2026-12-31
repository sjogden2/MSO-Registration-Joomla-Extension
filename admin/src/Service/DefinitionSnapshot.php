<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\Placeholders;
use Joomla\Component\Regforms\Site\Service\RecipientFields;
use Joomla\Database\DatabaseInterface;

/**
 * A tournament's definition (forms, fields, email templates) loaded once, with the resolution rules
 * EmailService applies to placeholders and recipients:
 *  - a template of form T resolves keys against T's chain (T, its parent, … the division), nearest first;
 *  - inside [[#each:c]] … [[/each]] keys resolve against T's direct child form with code c first, then
 *    fall through to T's chain;
 *  - [[form:field]] resolves only when that form is on the path.
 * Used by DefinitionReferences (what a delete breaks) and CodeRename (what a code change rewrites; recipients
 * are field ids and need no rewriting).
 */
class DefinitionSnapshot
{
    /** @var array<int, object> forms by id (id, parent_form_id, title, code, relationship_type, schedule_config) */
    public array $forms = [];

    /** @var array<int, array<int, object>> fields by form id, then field id (id, form_definition_id, name, label, field_type) */
    public array $fields = [];

    /** @var object[] email templates (id, form_definition_id, event, subject, body, recipient_fields and the failure_ ones) */
    public array $templates = [];

    public function __construct(DatabaseInterface $db, public readonly int $tournamentId)
    {
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'parent_form_id', 'title', 'code', 'relationship_type', 'schedule_config', 'team_field_id'])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
            ->order(['sort_order', 'id']))->loadObjectList() ?: [] as $form) {
            $form->id = (int) $form->id;
            $form->parent_form_id = (int) $form->parent_form_id;
            $this->forms[$form->id] = $form;
            $this->fields[$form->id] = [];
        }
        if (!$this->forms) {
            return;
        }
        $ids = implode(',', array_keys($this->forms));
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'name', 'label', 'field_type'])
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . " IN ($ids)")
            ->order(['sort_order', 'id']))->loadObjectList() ?: [] as $field) {
            $field->id = (int) $field->id;
            $field->form_definition_id = (int) $field->form_definition_id;
            $this->fields[$field->form_definition_id][$field->id] = $field;
        }
        $this->templates = $db->setQuery($db->getQuery(true)
            ->select(['id', 'form_definition_id', 'event', 'subject', 'body', 'recipient_fields', 'failure_subject', 'failure_body', 'failure_recipient_fields'])
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('form_definition_id') . " IN ($ids)")
            ->order('id'))->loadObjectList() ?: [];
        foreach ($this->templates as $tpl) {
            $tpl->id = (int) $tpl->id;
            $tpl->form_definition_id = (int) $tpl->form_definition_id;
        }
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

    /** $formId, its parent, … the division. */
    public function chain(int $formId): array
    {
        $chain = [];
        for ($id = $formId; $id && isset($this->forms[$id]) && !in_array($id, $chain, true); $id = $this->forms[$id]->parent_form_id) {
            $chain[] = $id;
        }

        return $chain;
    }

    /** $formId and every form beneath it, parents before children. */
    public function subtree(int $formId): array
    {
        $ids = [$formId];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($this->forms as $id => $form) {
                if ($form->parent_form_id === $ids[$i] && !in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /** The direct child form of $formId with code $code, or 0 (what [[#each:code]] in its templates iterates). */
    public function childByCode(int $formId, string $code): int
    {
        foreach ($this->forms as $id => $form) {
            if ($form->parent_form_id === $formId && $form->code === $code) {
                return $id;
            }
        }

        return 0;
    }

    /** The forms a simple placeholder key in a template of $formId is looked up in, nearest first. */
    public function resolutionPath(int $formId, ?string $eachCode = null): array
    {
        $chain = $this->chain($formId);
        $child = $eachCode !== null ? $this->childByCode($formId, $eachCode) : 0;

        return $child ? array_merge([$child], $chain) : $chain;
    }

    /** The forms on $path that have a field with code $code, nearest first. */
    public function formsWithField(array $path, string $code): array
    {
        return array_values(array_filter($path, fn ($id) => $this->fieldByCode($id, $code) !== null));
    }

    public function fieldByCode(int $formId, string $code): ?object
    {
        foreach ($this->fields[$formId] ?? [] as $field) {
            if ($field->name === $code) {
                return $field;
            }
        }

        return null;
    }

    /** The form with code $code, or 0. */
    public function formByCode(string $code): int
    {
        foreach ($this->forms as $id => $form) {
            if ($form->code === $code) {
                return $id;
            }
        }

        return 0;
    }

    /** The text parts of a template that hold placeholders: its own and its failure notice's subject and body */
    public const TEXT_PARTS = ['subject', 'body', 'failure_subject', 'failure_body'];

    /** Tokens of a template's text parts: [['part' => one of TEXT_PARTS] + Placeholders::tokens() entry, …]. */
    public function templateTokens(object $tpl): array
    {
        $tokens = [];
        foreach (self::TEXT_PARTS as $part) {
            foreach (Placeholders::tokens((string) ($tpl->{$part} ?? '')) as $token) {
                $tokens[] = ['part' => $part] + $token;
            }
        }

        return $tokens;
    }

    /** A template's recipient rows, its own and its failure notice's (RecipientFields::decode: field_id, field_name, legacy). */
    public function recipients(object $tpl): array
    {
        return array_merge(RecipientFields::decode($tpl->recipient_fields), RecipientFields::decode($tpl->failure_recipient_fields ?? null));
    }

    /** "the email template "Subject" of "Form"" */
    public function templateLabel(object $tpl): string
    {
        return Text::sprintf('COM_REGFORMS_REF_TEMPLATE', $tpl->subject, $this->forms[$tpl->form_definition_id]->title ?? '?');
    }
}
