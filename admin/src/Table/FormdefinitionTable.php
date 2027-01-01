<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Administrator\Service\CodeRename;
use Joomla\Component\Regforms\Administrator\Service\DefinitionSnapshot;
use Joomla\Component\Regforms\Administrator\Service\DependencyCheck;
use Joomla\Component\Regforms\Administrator\Service\FormStructure;
use Joomla\Component\Regforms\Administrator\Service\ListOrder;
use Joomla\Component\Regforms\Administrator\Service\ScheduleEvents;
use Joomla\Component\Regforms\Administrator\Service\SolverConfig;
use Joomla\Component\Regforms\Administrator\Service\TeamField;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\PairConfig;
use Joomla\Component\Regforms\Site\Service\SharedSlots;
use Joomla\Component\Regforms\Site\Service\TeamList;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseDriver;

class FormdefinitionTable extends Table
{
    /** Placeholder rewrite for a code rename, planned in check() and applied in store(). */
    private ?array $renamePlan = null;

    /** The question order the editor posted (N25), and the order check() planned to write in store(). */
    private ?array $postedOrder = null;
    private ?array $orderPlan = null;

    public function setPostedOrder(?array $ids): void
    {
        $this->postedOrder = $ids;
    }

    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_form_definitions', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->tournament_id)) {
            $this->setError(Text::_('COM_REGFORMS_ERR_FORM_NO_TOURNAMENT'));
            return false;
        }

        if (empty($this->relationship_type)) {
            $this->relationship_type = 'division';
        }

        if (!in_array($this->relationship_type, ['division', 'sub_form', 'linked'])) {
            $this->setError(Text::_('COM_REGFORMS_ERR_FORM_TYPE'));
            return false;
        }

        // Sub-forms and linked forms must have a parent (UI: "Attached to")
        if ($this->relationship_type !== 'division' && empty($this->parent_form_id)) {
            $this->setError(Text::_('COM_REGFORMS_ERR_FORM_NOT_ATTACHED'));
            return false;
        }

        // Divisions must not have a parent
        if ($this->relationship_type === 'division') {
            $this->parent_form_id = null;
        }

        // Max Entries (P9): no default for a sub-form, so a new one is not silently limited to one entry
        if ($this->relationship_type === 'sub_form') {
            if ((int) $this->max_instances < 1) {
                $this->setError(Text::_('COM_REGFORMS_ERR_FORM_MAX_ENTRIES'));
                return false;
            }
        } elseif ((int) $this->max_instances < 1) {
            $this->max_instances = 1;
        }

        // Team field (divisions only): a one-choice question of this form (TeamField)
        if ($this->relationship_type !== 'division' || !(int) $this->team_field_id) {
            $this->team_field_id = null;
        } elseif ($problem = TeamField::problem(TeamField::load($this->getDbo(), (int) $this->team_field_id), (int) $this->id)) {
            $this->setError(Text::_('COM_REGFORMS_FD_NOT_SAVED') . ' ' . $problem);
            return false;
        }

        if (empty($this->title)) {
            $this->title = Text::_('COM_REGFORMS_NEW_FORM_TITLE');
        }

        // Auto-generate or sanitize code (URL-safe, matching field code format)
        if (empty($this->code)) {
            $this->code = OutputFilter::stringURLSafe($this->title);
        } else {
            $this->code = OutputFilter::stringURLSafe($this->code);
        }

        // Form codes key [[form-code:field]] placeholders and email blocks, so they must be unique per tournament
        $db = $this->getDbo();
        $clash = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('tournament_id') . ' = ' . (int) $this->tournament_id)
                ->where($db->quoteName('code') . ' = ' . $db->quote($this->code))
                ->where($db->quoteName('id') . ' != ' . (int) $this->id)
        )->loadResult();
        if ($clash) {
            $this->setError(Text::sprintf('COM_REGFORMS_ERR_FORM_CODE_TAKEN', $this->code));
            return false;
        }

        if (!$this->checkScheduleConfig()) {
            return false;
        }

        // ... nor the shared timeslots of its questions (SharedSlots: single selection, one question per division)
        if ($problems = SharedSlots::formChangeProblems($db, (int) $this->tournament_id, (int) $this->id, (string) $this->title,
            (int) $this->parent_form_id, (string) $this->relationship_type, $this->schedule_config)) {
            $this->setError(Text::_('COM_REGFORMS_FD_NOT_SAVED') . ' ' . implode(' ', $problems));
            return false;
        }

        // P11: the Form Type is fixed once the form has questions or attached forms; a form is not attached below itself,
        // nor elsewhere while it or a form below it has entries (FormStructure)
        if ((int) $this->id && ($refusals = FormStructure::load($db, (int) $this->id)->refusals((int) $this->parent_form_id, (string) $this->relationship_type))) {
            $this->setError(Text::_('COM_REGFORMS_FD_NOT_SAVED') . ' ' . implode(' ', $refusals));
            return false;
        }

        // A new parent or relationship may not break a question that depends on another (DependencyCheck)
        if ((int) $this->id) {
            $refusals = DependencyCheck::load($db, (int) $this->tournament_id)
                ->formChangeRefusals((int) $this->id, (int) $this->parent_form_id, (string) $this->relationship_type);
            if ($refusals) {
                $this->setError(Text::_('COM_REGFORMS_FD_NOT_SAVED') . ' ' . implode(' ', $refusals));
                return false;
            }
        }

        // A changed code rewrites the email placeholders that use it (CodeRename)
        $this->renamePlan = null;
        if ((int) $this->id) {
            $plan = (new CodeRename(new DefinitionSnapshot($db, (int) $this->tournament_id)))->formRename((int) $this->id, $this->code);
            if ($plan['refusals']) {
                $this->setError(Text::_('COM_REGFORMS_ERR_FORM_CODE_NOT_CHANGED') . ' ' . implode(' ', array_unique($plan['refusals'])));
                return false;
            }
            $this->renamePlan = $plan;
        }

        // The question order (N25): refused when the list changed elsewhere since the page was opened
        $this->orderPlan = null;
        if ((int) $this->id && $this->postedOrder !== null) {
            $plan = ListOrder::questionsPlan($db, (int) $this->id, $this->postedOrder);
            if (is_string($plan)) {
                $this->setError($plan);
                return false;
            }
            $this->orderPlan = $plan;
        }

        return true;
    }

    /**
     * The schedule configuration must be JSON, each block event must name a choice of the Student Events Field it
     * refers to (ScheduleEvents), its solver cutoffs and pair settings must be complete (SolverConfig, PairConfig), and its
     * team lists must parse with no team in two timeslots of one block event (TeamList::blockEventErrors). Empty = no
     * schedule configuration.
     */
    private function checkScheduleConfig(): bool
    {
        $raw = $this->schedule_config;
        if (is_array($raw) || is_object($raw)) {
            $raw = json_encode($raw);
            $this->schedule_config = $raw;
        }
        $raw = trim((string) $raw);
        if ($raw === '' || $raw === '{}' || $raw === 'null') {
            return true;
        }
        $config = json_decode($raw, true);
        if (!is_array($config)) {
            $this->setError(Text::_('COM_REGFORMS_ERR_SCHEDULE_CONFIG_JSON'));
            return false;
        }
        // A multi-column question can be the team number, but not the student name or events question (Phase 13b)
        $db = $this->getDbo();
        $refs = is_array($config['fieldRefs'] ?? null) ? $config['fieldRefs'] : [];
        foreach (['studentNameFieldId' => 'COM_REGFORMS_FD_REF_STUDENT_NAME', 'studentEventsFieldId' => 'COM_REGFORMS_FD_REF_STUDENT_EVENTS'] as $key => $label) {
            $id = (int) ($refs[$key] ?? 0);
            if ($id && $db->setQuery($db->getQuery(true)->select($db->quoteName('field_type'))->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('id') . ' = ' . $id))->loadResult() === MultiColumn::TYPE) {
                $this->setError(Text::sprintf('COM_REGFORMS_ERR_SCHEDULE_REF_MULTI', Text::_($label)));
                return false;
            }
        }
        $blockEvents = is_array($config['blockEvents'] ?? null) ? $config['blockEvents'] : [];
        $solverConfig = is_array($config['solverConfig'] ?? null) ? $config['solverConfig'] : [];
        $events = $blockEvents ? ScheduleEvents::eventsField($this->getDbo(), $config) : null;
        if ($blockEvents) {
            if ($errors = array_merge(ScheduleEvents::blockEventErrors($blockEvents, $events['options'] ?? null, $events['label'] ?? ''),
                ScheduleEvents::blockEventPassingErrors($blockEvents))) {
                $this->setError(Text::sprintf('COM_REGFORMS_ERR_PREFIX_BLOCK_EVENTS', implode(' ', $errors)));
                return false;
            }
        }
        if ($errors = SolverConfig::errors($solverConfig)) {
            $this->setError(Text::sprintf('COM_REGFORMS_ERR_PREFIX_SOLVER', implode(' ', $errors)));
            return false;
        }
        if (is_array($config['pairing'] ?? null)) {
            $questions = [];
            if ((int) $this->id) {
                foreach ($db->setQuery($db->getQuery(true)->select($db->quoteName(['id', 'label']))->from($db->quoteName('#__regforms_form_fields'))
                    ->where($db->quoteName('form_definition_id') . ' = ' . (int) $this->id)
                    ->where($db->quoteName('field_type') . ' = ' . $db->quote('SCHEDULE')))->loadObjectList() ?: [] as $q) {
                    $questions[(int) $q->id] = (string) $q->label;
                }
            }
            if ($errors = PairConfig::errors($config['pairing'], $questions)) {
                $this->setError(Text::sprintf('COM_REGFORMS_ERR_PREFIX_PAIRS', implode(' ', $errors)));
                return false;
            }
        }
        $errors = TeamList::blockEventErrors($blockEvents);
        if ($errors) {
            $this->setError(Text::sprintf('COM_REGFORMS_ERR_PREFIX_TEAM_LISTS', implode(' ', $errors)));
            return false;
        }

        return true;
    }

    public function store($updateNulls = true): bool
    {
        // Hidden tournaments are locked: the one the form is in and the one it would be in
        $lock = TournamentLock::lockError($this->getDbo(), (int) $this->tournament_id, TournamentLock::tournamentOf($this->getDbo(), 'form', (int) $this->id));
        if ($lock !== null) {
            $this->setError($lock);
            return false;
        }

        $date = Factory::getDate()->toSql();

        if (empty($this->id)) {
            $this->created = $date;

            // Auto-assign sort_order to end of list
            $db = $this->getDbo();
            $query = $db->getQuery(true)
                ->select('COALESCE(MAX(' . $db->quoteName('sort_order') . '), -1) + 1')
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('tournament_id') . ' = ' . (int) $this->tournament_id);
            $this->sort_order = (int) $db->setQuery($query)->loadResult();
        }

        $this->modified = $date;

        // Normalize schedule_config: empty string or invalid JSON → null
        if (empty($this->schedule_config) || $this->schedule_config === '{}') {
            $this->schedule_config = null;
        } elseif (is_string($this->schedule_config)) {
            $decoded = json_decode($this->schedule_config);
            if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
                $this->schedule_config = null;
            }
        }

        if (empty($this->renamePlan['templates']) && !$this->orderPlan) {
            return parent::store($updateNulls);
        }
        $db = $this->getDbo();
        $db->transactionStart();
        try {
            if (!parent::store($updateNulls)) {
                $db->transactionRollback();
                return false;
            }
            if (!empty($this->renamePlan['templates'])) {
                CodeRename::apply($db, $this->renamePlan);
            }
            if ($this->orderPlan) {
                ListOrder::write($db, '#__regforms_form_fields', $this->orderPlan);
            }
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }
        $this->renamePlan = null;
        $this->orderPlan = null;

        return true;
    }

    public function delete($pk = null): bool
    {
        $db = $this->getDbo();
        $lock = TournamentLock::lockError($db, TournamentLock::tournamentOf($db, 'form', (int) ($pk ?? $this->id)));
        if ($lock !== null) {
            $this->setError($lock);
            return false;
        }

        return parent::delete($pk);
    }
}
