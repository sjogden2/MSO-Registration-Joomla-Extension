<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Administrator\Model\FormfieldModel;
use Joomla\Component\Regforms\Administrator\Service\CodeRename;
use Joomla\Component\Regforms\Administrator\Service\DefinitionReferences;
use Joomla\Component\Regforms\Administrator\Service\DefinitionSnapshot;
use Joomla\Component\Regforms\Administrator\Service\ScheduleEvents;
use Joomla\Component\Regforms\Administrator\Service\DependencyCheck;
use Joomla\Component\Regforms\Administrator\Service\TeamField;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\PairConfig;
use Joomla\Component\Regforms\Site\Service\SharedSlots;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseDriver;

class FormfieldTable extends Table
{
    /** Placeholder rewrite for a code rename, planned in check() and applied in store(). */
    private ?array $renamePlan = null;

    /** Shared timeslots (SharedSlots): the tournament's schedule questions as check() read them, when the save writes others. */
    private ?array $sharedFields = null;

    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_form_fields', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->form_definition_id)) {
            $this->setError('Form definition ID is required.');
            return false;
        }

        if (empty($this->field_type)) {
            $this->setError('Field type is required.');
            return false;
        }

        // Only the types the editor offers (P23: Rating is gone; a stored one is not saved again as Rating)
        $types = FormfieldModel::getFieldTypes();
        if (!isset($types[$this->field_type])) {
            $this->setError(Text::sprintf('COM_REGFORMS_Q_TYPE_REFUSED', $this->field_type));
            return false;
        }
        // P22: a question with nothing to answer is never required
        if (in_array($this->field_type, FormfieldModel::NO_ANSWER_TYPES, true)) {
            $this->required = 0;
        }

        if (empty($this->label)) {
            $this->setError('Field label is required.');
            return false;
        }

        // Always sanitize the name to be URL-safe (matching tournament slug format)
        if (empty($this->name)) {
            $this->name = OutputFilter::stringURLSafe($this->label);
        } else {
            $this->name = OutputFilter::stringURLSafe($this->name);
        }

        // Field codes key email placeholders and linked-form auto-fill, so they must be unique per form
        $db = $this->getDbo();
        $clash = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $this->form_definition_id)
                ->where($db->quoteName('name') . ' = ' . $db->quote($this->name))
                ->where($db->quoteName('id') . ' != ' . (int) $this->id)
        )->loadResult();
        if ($clash) {
            $this->setError('Another field in this form already uses the code "' . $this->name . '". Field codes must be unique within a form.');
            return false;
        }

        // A SCHEDULE field's event is a choice of the form's Student Events Field (ScheduleEvents)
        if ($this->field_type === 'SCHEDULE') {
            $config = is_string($this->field_config) ? json_decode($this->field_config, true) : (array) $this->field_config;
            $events = ScheduleEvents::eventsField($db, ScheduleEvents::configOfForm($db, (int) $this->form_definition_id));
            $error = ScheduleEvents::nameError((string) (($config ?: [])['fullName'] ?? ''), $events['options'] ?? null, $events['label'] ?? '', 'Full Event Name')
                ?? ScheduleEvents::passingTimeError(($config ?: [])['passingTime'] ?? 0, 'Passing Time')
                ?? ScheduleEvents::timePreferenceError(($config ?: [])['timePreference'] ?? null, 'Field "' . $this->label . '"');
            if ($error !== null) {
                $this->setError($error);
                return false;
            }
        }

        // A multi-column question's table is checked and stored in its canonical form (MultiColumn)
        if ($this->field_type === MultiColumn::TYPE) {
            $config = is_string($this->field_config) ? json_decode($this->field_config, true) : (array) $this->field_config;
            $table = MultiColumn::table(is_array($config) ? $config : []);
            if ($problems = MultiColumn::problems($table)) {
                $this->setError(implode(' ', $problems));
                return false;
            }
            // ... and not a question the schedule reads as a student name or events (it can be the team number)
            if ((int) $this->id && ($ref = DependencyCheck::load($db, DefinitionSnapshot::tournamentOfForm($db, (int) $this->form_definition_id))->scheduleRefs[(int) $this->id] ?? null)
                && $ref !== DefinitionReferences::SCHEDULE_REFS['teamNumberFieldId']) {
                $this->setError('This question is the schedule\'s ' . $ref . ': it cannot be a Dropdown (Several Columns) question.');
                return false;
            }
            $config = is_array($config) ? $config : [];
            $config['table'] = MultiColumn::toConfig($table);
            // Option limits (13b step 5b): one per row, by its key; a limit whose row is gone is dropped
            $limits = array_filter(array_intersect_key(is_array($config['optionLimits'] ?? null) ? $config['optionLimits'] : [],
                array_flip(MultiColumn::keys($table))), fn ($n) => is_numeric($n) && (int) $n > 0);
            $config['optionLimits'] = (object) array_map('intval', $limits);   // an object even for keys "0", "1", …
            if (!$limits) {
                unset($config['optionLimits']);
            }
            $this->field_config = json_encode($config);
            $this->options = null;
        }

        // A paired question (the form's pair settings) stays a schedule question: untick it there first
        if ((int) $this->id && $this->field_type !== 'SCHEDULE') {
            $paired = PairConfig::of(ScheduleEvents::configOfForm($db, (int) $this->form_definition_id))['fieldIds'];
            if (in_array((int) $this->id, $paired, true)) {
                $this->setError('This question is a paired event in the pair settings of its form: it must stay a Schedule question. Untick it there first.');
                return false;
            }
        }

        // Shared timeslots (plan Phase 13c): the list must pass SharedSlots::problems(); a question in a group stays a Schedule question
        $this->sharedFields = null;
        $snapshot = SharedSlots::snapshot($db, DefinitionSnapshot::tournamentOfForm($db, (int) $this->form_definition_id));
        $stored = SharedSlots::of($snapshot['fields'][(int) $this->id]['config'] ?? []);
        if ($this->field_type !== 'SCHEDULE') {
            if ($stored) {
                $this->setError('This question shares its timeslots with "' . implode('", "', array_map(fn ($id) => SharedSlots::name($id, $snapshot['fields'], $snapshot['forms']), $stored))
                    . '": it must stay a Schedule question. Remove the shared timeslots first.');
                return false;
            }
        } else {
            $config = is_string($this->field_config) ? json_decode($this->field_config, true) : (array) $this->field_config;
            $wanted = SharedSlots::of(is_array($config) ? $config : []);
            if ($problems = SharedSlots::problems((int) $this->id, (int) $this->form_definition_id, $wanted, $snapshot['fields'], $snapshot['forms'])) {
                $this->setError(implode(' ', $problems));
                return false;
            }
            if ($wanted || $stored) {
                $this->sharedFields = $snapshot['fields'];
            }
        }

        // A form's team field stays a one-choice question (TeamField)
        if ((int) $this->id && !in_array($this->field_type, TeamField::TYPES, true)
            && ($forms = TeamField::formsUsing($db, (int) $this->id))) {
            $this->setError('This question is the team field of "' . implode('", "', $forms) . '": it must stay a Dropdown or Radio (single select) question. Choose another team field in the form\'s settings first.');
            return false;
        }

        // Show rules (#6): this question's own rule must be sound, and the save may not break another's
        $tournamentId = DefinitionSnapshot::tournamentOfForm($db, (int) $this->form_definition_id);
        $refusals = DependencyCheck::fieldSaveRefusals($db, $tournamentId, (int) $this->id, DependencyCheck::fieldRow(
            $this->form_definition_id, $this->sort_order ?? 0, $this->label, $this->field_type, $this->options, $this->field_config));
        if ($refusals) {
            $this->setError(implode(' ', $refusals));
            return false;
        }

        // A changed code rewrites the email placeholders that use it (CodeRename)
        $this->renamePlan = null;
        if ((int) $this->id) {
            $tournamentId = DefinitionSnapshot::tournamentOfForm($db, (int) $this->form_definition_id);
            // A multi-column question's columns whose code changes (same column id, new code): [[code.column]] follows
            $columns = $this->field_type !== MultiColumn::TYPE ? [] : MultiColumn::columnRenames(
                MultiColumn::table((string) $db->setQuery($db->getQuery(true)->select($db->quoteName('field_config'))
                    ->from($db->quoteName('#__regforms_form_fields'))->where($db->quoteName('id') . ' = ' . (int) $this->id))->loadResult()),
                MultiColumn::table(is_string($this->field_config) ? $this->field_config : (array) $this->field_config));
            $plan = (new CodeRename(new DefinitionSnapshot($db, $tournamentId)))->fieldRename((int) $this->id, $this->name, $columns);
            if ($plan['refusals']) {
                $this->setError('The field code was not changed. ' . implode(' ', array_unique($plan['refusals'])));
                return false;
            }
            $this->renamePlan = $plan;
        }

        return true;
    }

    public function store($updateNulls = true): bool
    {
        // Hidden tournaments are locked: the one the row is in and the one it would be in
        $db = $this->getDbo();
        $lock = TournamentLock::lockError($db, TournamentLock::tournamentOf($db, 'form', (int) $this->form_definition_id), TournamentLock::tournamentOf($db, 'field', (int) $this->id));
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
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $this->form_definition_id);
            $this->sort_order = (int) $db->setQuery($query)->loadResult();
        }

        $this->modified = $date;

        // Normalize JSON fields: arrays get encoded, empty/invalid strings become null
        foreach (['options', 'validation_rules', 'field_config'] as $jsonField) {
            $val = $this->{$jsonField};

            if (is_array($val)) {
                $this->{$jsonField} = json_encode($val);
            } elseif (is_string($val)) {
                $trimmed = trim($val);
                if ($trimmed === '' || json_decode($trimmed) === null && $trimmed !== 'null') {
                    $this->{$jsonField} = null;
                } else {
                    $this->{$jsonField} = $trimmed;
                }
            } else {
                $this->{$jsonField} = null;
            }
        }

        if (empty($this->renamePlan['templates']) && $this->sharedFields === null) {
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
            // Shared timeslots: the other questions of the group get this question's timeslots, length and Timeslot Use (SharedSlots::plan)
            if ($this->sharedFields !== null) {
                SharedSlots::write($db, SharedSlots::plan((int) $this->id, json_decode((string) $this->field_config, true) ?: [], $this->sharedFields));
            }
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }
        $this->renamePlan = null;
        $this->sharedFields = null;

        return true;
    }

    public function delete($pk = null): bool
    {
        $db = $this->getDbo();
        $lock = TournamentLock::lockError($db, TournamentLock::tournamentOf($db, 'field', (int) ($pk ?? $this->id)));
        if ($lock !== null) {
            $this->setError($lock);
            return false;
        }

        $id = (int) ($pk ?? $this->id);
        [$formId, $tournamentId] = DefinitionSnapshot::formOfField($db, $id);
        if (!parent::delete($pk)) {
            return false;
        }
        // A deleted question leaves the shared timeslots of the others; they keep theirs (the delete dialog says so)
        SharedSlots::forget($db, $tournamentId, [$id]);
        // A deleted paired question leaves the form's pair settings (the delete dialog says so: DefinitionReferences)
        $config = ScheduleEvents::configOfForm($db, $formId);
        if (in_array($id, PairConfig::of($config)['fieldIds'], true)) {
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_form_definitions'))
                ->set($db->quoteName('schedule_config') . ' = ' . $db->quote(json_encode(PairConfig::withoutField($config, $id))))
                ->where($db->quoteName('id') . ' = ' . $formId))->execute();
        }
        // A deleted team field leaves its form without one (the delete dialog says so: DefinitionReferences)
        $db->setQuery($db->getQuery(true)
            ->update($db->quoteName('#__regforms_form_definitions'))
            ->set($db->quoteName('team_field_id') . ' = NULL')
            ->where($db->quoteName('team_field_id') . ' = ' . $id))->execute();

        return true;
    }
}
