<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Service\RecipientFields;
use Joomla\Database\DatabaseInterface;

/**
 * Warnings for Write back (#80, decision 5): a family that can change an email address that receives emails can
 * redirect those emails (and the links in them); one that can change the schedule's Team number field can move its
 * team. Shown in the admin only, never on the public site; the save goes through - which questions families may
 * change is the admin's call. Design: tech_docs/design/parent-fields.md; tech_docs/SECURITY.md, "Write back".
 */
final class WriteBackWarnings
{
    private DependencyCheck $check;
    /** @var array<int, string[]> field id => subjects of the templates that send to it */
    private array $recipientOf = [];

    public function __construct(DatabaseInterface $db, int $tournamentId)
    {
        $this->check = DependencyCheck::load($db, $tournamentId);
        if (!$this->check->forms) {
            return;
        }
        foreach ($db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['subject', 'recipient_fields']))
            ->from($db->quoteName('#__regforms_email_templates'))
            ->whereIn($db->quoteName('form_definition_id'), array_keys($this->check->forms))
            ->order($db->quoteName('id')))->loadObjectList() ?: [] as $tpl) {
            foreach (RecipientFields::fieldIds(RecipientFields::decode($tpl->recipient_fields)) as $fieldId) {
                $this->recipientOf[(int) $fieldId][] = (string) $tpl->subject;
            }
        }
    }

    /**
     * What families using $familyFormId could do if they could change question $sourceId ('' = nothing to warn about).
     */
    public function forSource(int $sourceId, int $familyFormId): string
    {
        $source = $this->check->fields[$sourceId] ?? null;
        if (!$source) {
            return '';
        }
        $who = 'Families using "' . $this->check->formTitle($familyFormId) . '" can change "' . $source['label'] . '" ('
            . $this->check->formTitle($source['form']) . ')';
        $lines = [];
        if ($source['type'] === 'EMAIL' && !empty($this->recipientOf[$sourceId])) {
            $lines[] = $who . ', which receives ' . implode(', ', array_map(fn ($s) => '"' . $s . '"', array_unique($this->recipientOf[$sourceId])))
                . ': they could redirect those emails.';
        }
        if (isset($this->check->scheduleRefs[$sourceId]) && $this->check->scheduleRefs[$sourceId] === DefinitionReferences::SCHEDULE_REFS['teamNumberFieldId']) {
            $lines[] = $who . ', the schedule\'s ' . $this->check->scheduleRefs[$sourceId]
                . ': they could move their team in the block schedule and the Schedule Solver.';
        }

        return implode(' ', $lines);
    }

    /** [question id => warning] for every question families using $familyFormId could change (field editor). */
    public function sources(int $familyFormId): array
    {
        $out = [];
        foreach (array_keys($this->check->fields) as $id) {
            if ($text = $this->forSource($id, $familyFormId)) {
                $out[$id] = $text;
            }
        }

        return $out;
    }

    /** The warning for saving question $fieldId as it is now ('' when it does not write back, or nothing to warn about). */
    public function forQuestion(int $fieldId): string
    {
        $field = $this->check->fields[$fieldId] ?? null;
        if (!$field || ($field['fill']['mode'] ?? '') !== 'writeback') {
            return '';
        }

        return $this->forSource($field['fill']['fieldId'], $field['form']);
    }

    /**
     * [email question id => warning] for the email template editor: the questions some Write back question writes to,
     * so a family can change the address.
     */
    public function recipients(): array
    {
        $out = [];
        foreach ($this->check->fields as $id => $field) {
            if (($field['fill']['mode'] ?? '') !== 'writeback') {
                continue;
            }
            $source = $this->check->fields[$field['fill']['fieldId']] ?? null;
            if (!$source || $source['type'] !== 'EMAIL') {
                continue;
            }
            $out[$field['fill']['fieldId']][] = 'Families using "' . $this->check->formTitle($field['form']) . '" can change "' . $source['label']
                . '" ("' . $field['label'] . '" writes back to it): they could redirect these emails.';
        }

        return array_map(fn ($lines) => implode(' ', $lines), $out);
    }
}
