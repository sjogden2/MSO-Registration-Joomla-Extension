<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

/**
 * Where a saved form sits in its tournament's tree, and what changing that does (plan Phase 10, P11):
 * the Form Type is fixed once the form has questions or attached forms; a form can be attached elsewhere
 * (its attached forms move with it) unless it or a form below it has entries. tech_docs/ADMIN.md "Form editor".
 */
final class FormStructure
{
    /** @var array<int, object> id => row (id, title, parent_form_id, relationship_type) of the tournament's forms */
    private array $forms;

    private function __construct(private DatabaseInterface $db, private int $formId)
    {
        $tournamentId = (int) $db->setQuery($db->getQuery(true)->select('tournament_id')
            ->from($db->quoteName('#__regforms_form_definitions'))->where('id = ' . $formId))->loadResult();
        $this->forms = $tournamentId ? ($db->setQuery($db->getQuery(true)
            ->select(['id', 'title', 'parent_form_id', 'relationship_type'])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where('tournament_id = ' . $tournamentId))->loadObjectList('id') ?: []) : [];
    }

    public static function load(DatabaseInterface $db, int $formId): self
    {
        return new self($db, $formId);
    }

    /** The forms attached below this one, at any depth (ids, tree order not kept). */
    public function descendants(): array
    {
        $out = [];
        $queue = [$this->formId];
        while ($queue) {
            $id = array_shift($queue);
            foreach ($this->forms as $f) {
                if ((int) $f->parent_form_id === $id && !isset($out[(int) $f->id]) && (int) $f->id !== $this->formId) {
                    $out[(int) $f->id] = true;
                    $queue[] = (int) $f->id;
                }
            }
        }

        return array_keys($out);
    }

    /** Questions of this form and forms attached directly to it: [questions, attached forms]. */
    public function counts(): array
    {
        $db = $this->db;
        $questions = (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__regforms_form_fields'))
            ->where('form_definition_id = ' . $this->formId))->loadResult();
        $attached = count(array_filter($this->forms, fn ($f) => (int) $f->parent_form_id === $this->formId));

        return [$questions, $attached];
    }

    /** The Form Type cannot change any more (it has questions or attached forms). */
    public function typeFixed(): bool
    {
        return isset($this->forms[$this->formId]) && array_sum($this->counts()) > 0;
    }

    /** Entries of this form and the forms below it (test entries included). */
    public function entries(): int
    {
        $db = $this->db;
        $ids = array_merge([$this->formId], $this->descendants());

        return (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__regforms_submissions'))
            ->whereIn('form_definition_id', $ids))->loadResult();
    }

    /** What a save with this type and parent would break: [message, ...] (FormdefinitionTable::check, the save dialog). */
    public function refusals(int $parentId, string $type): array
    {
        $form = $this->forms[$this->formId] ?? null;
        if ($form === null) {
            return [];
        }
        $out = [];
        if ($type !== $form->relationship_type && $this->typeFixed()) {
            [$questions, $attached] = $this->counts();
            $out[] = Text::sprintf('COM_REGFORMS_FD_TYPE_FIXED_REFUSED', FormRoles::label($form->relationship_type),
                Text::plural('COM_REGFORMS_FD_N_QUESTIONS', $questions), Text::plural('COM_REGFORMS_FD_N_ATTACHED', $attached));
        }
        $parentId = $type === 'division' ? 0 : $parentId;
        if ($parentId && ($parentId === $this->formId || in_array($parentId, $this->descendants(), true))) {
            $out[] = Text::sprintf('COM_REGFORMS_FD_PARENT_BELOW_REFUSED', $this->title($parentId));
        } elseif ($parentId !== (int) $form->parent_form_id && ($entries = $this->entries())) {
            $out[] = Text::plural('COM_REGFORMS_FD_MOVE_ENTRIES_REFUSED', $entries, $this->title((int) $form->parent_form_id) ?: Text::_('COM_REGFORMS_FD_NO_FORM'));
        }

        return $out;
    }

    /** The save dialog's group for a new parent: which forms move with it, or null when the parent stays. */
    public function moveImpact(int $parentId, string $type): ?array
    {
        $form = $this->forms[$this->formId] ?? null;
        $parentId = $type === 'division' ? 0 : $parentId;
        if ($form === null || $parentId === (int) $form->parent_form_id) {
            return null;
        }
        $moving = array_map(fn (int $id) => '"' . $this->forms[$id]->title . '"', $this->descendants());
        $title = $parentId
            ? Text::sprintf('COM_REGFORMS_FD_MOVE_TITLE', $form->title, $this->title($parentId))
            : Text::sprintf('COM_REGFORMS_FD_MOVE_TITLE_DIVISION', $form->title);

        return ['title' => $title, 'lines' => [$moving
            ? Text::sprintf('COM_REGFORMS_FD_MOVE_WITH', implode(', ', $moving))
            : Text::_('COM_REGFORMS_FD_MOVE_ALONE')]];
    }

    private function title(int $id): string
    {
        return isset($this->forms[$id]) ? (string) $this->forms[$id]->title : '';
    }
}
