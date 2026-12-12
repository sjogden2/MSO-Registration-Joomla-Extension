<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * Show rules (#6) after answers changed: stored answers of questions a rule now hides are removed, top down
 * through the entries below, each recorded as a "rule" change. Used by public edits, write back and the CSV
 * import, so all three remove the same answers.
 */
final class RuleCleanup
{
    /** Answers removed by this instance so far (the CSV import reports it). */
    public int $removed = 0;

    public function __construct(private DatabaseInterface $db, private SubmissionValidator $validator)
    {
    }

    /**
     * Answers (field id => value) of a stored entry and every entry above it: the show rule sources of the
     * entries below it. Never sent to the browser.
     */
    public function chainAnswers(int $submissionId): array
    {
        $db = $this->db;
        $answers = [];
        $seen = [];
        $reader = new Answers($db);
        while ($submissionId && !isset($seen[$submissionId])) {
            $seen[$submissionId] = true;
            $answers += $reader->forEntry($submissionId);
            $submissionId = (int) $db->setQuery($db->getQuery(true)
                ->select($db->quoteName('parent_submission_id'))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . $submissionId))->loadResult();
        }

        return $answers;
    }

    /** After an entry's answers changed outside its own save (write back, import): its rules, then those below. */
    public function atEntry(int $submissionId, int $tournamentId): void
    {
        $db = $this->db;
        $entry = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['form_definition_id', 'parent_submission_id']))
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('id') . ' = ' . $submissionId))->loadObject();
        $formDef = $this->validator->getFormDefinition($tournamentId, (int) $entry->form_definition_id);
        $own = (new Answers($db))->forEntry($submissionId);
        $above = $entry->parent_submission_id ? $this->chainAnswers((int) $entry->parent_submission_id) : [];
        $hidden = array_keys(array_filter(ShowRules::visibility($this->validator->formRules($formDef), $own + $above), fn ($s) => !$s));
        $this->removed += count((new ValueWriter($db))->clear($submissionId, $hidden, ValueWriter::RULE));
        $this->below($submissionId, array_diff_key($own, array_flip($hidden)) + $above, $tournamentId);
    }

    /**
     * After an entry's answers changed: remove the answers of the entries below it whose questions a show
     * rule now hides, top down, recorded as "rule" changes. $answers: the entry's answers and its chain's.
     */
    public function below(int $submissionId, array $answers, int $tournamentId): void
    {
        $db = $this->db;
        $children = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'form_definition_id']))
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('parent_submission_id') . ' = ' . $submissionId))->loadObjectList() ?: [];
        $writer = new ValueWriter($db);
        $reader = new Answers($db);
        foreach ($children as $child) {
            $formDef = $this->validator->getFormDefinition($tournamentId, (int) $child->form_definition_id);
            $own = $reader->forEntry((int) $child->id);
            $shown = ShowRules::visibility($this->validator->formRules($formDef), $own + $answers);
            $hidden = array_keys(array_filter($shown, fn ($s) => !$s));
            $this->removed += count($writer->clear((int) $child->id, $hidden, ValueWriter::RULE));
            $this->below((int) $child->id, array_diff_key($own, array_flip($hidden)) + $answers, $tournamentId);
        }
    }
}
