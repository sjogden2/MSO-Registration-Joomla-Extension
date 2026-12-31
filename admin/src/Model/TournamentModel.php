<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\AddressList;
use Joomla\Component\Regforms\Site\Service\FillFrom;
use Joomla\Component\Regforms\Site\Service\MultiColumn;
use Joomla\Component\Regforms\Site\Service\PairConfig;
use Joomla\Component\Regforms\Site\Service\SharedSlots;
use Joomla\Component\Regforms\Site\Service\RecipientFields;
use Joomla\Component\Regforms\Site\Service\SubmissionTree;
use Joomla\Component\Regforms\Administrator\Service\ScheduleEvents;
use Joomla\Component\Regforms\Administrator\Service\SetupCheck;
use Joomla\Component\Regforms\Administrator\Service\TeamField;
use Joomla\Component\Regforms\Site\Service\TeamList;
use Joomla\Component\Regforms\Site\Service\TournamentSender;
use Joomla\Component\Regforms\Administrator\Table\TournamentTable;

class TournamentModel extends AdminModel
{
    protected $text_prefix = 'COM_REGFORMS_TOURNAMENT';

    public function getTable($name = 'Tournament', $prefix = 'Administrator', $options = [])
    {
        return parent::getTable($name, $prefix, $options);
    }

    public function getForm($data = [], $loadData = true): Form|bool
    {
        $form = $this->loadForm('com_regforms.tournament', 'tournament', ['control' => 'jform', 'load_data' => $loadData]);

        if (empty($form)) {
            return false;
        }

        return $form;
    }

    /** The posted forms order (N25), handed to the table, which checks and writes it in the same save. */
    private ?array $postedOrder = null;

    public function save($data)
    {
        $this->postedOrder = isset($data['form_order']) && is_array($data['form_order']) ? array_values($data['form_order']) : null;
        unset($data['form_order']);

        return parent::save($data);
    }

    protected function prepareTable($table)
    {
        parent::prepareTable($table);
        $table->setPostedOrder($this->postedOrder);
    }

    protected function loadFormData(): mixed
    {
        $data = Factory::getApplication()->getUserState('com_regforms.edit.tournament.data', []);

        if (empty($data)) {
            $data = $this->getItem();
        }

        return $data;
    }

    /**
     * Get form definitions for this tournament.
     */
    public function getFormDefinitions(int $tournamentId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->order([$db->quoteName('sort_order') . ' ASC', $db->quoteName('id') . ' ASC']);

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /** Warnings produced by the last import (shown to the admin). */
    public array $importWarnings = [];

    /** The tournament's sender columns (#30), copied by duplicate, export and import. */
    private const SENDER_COLUMNS = ['email_from', 'email_from_name', 'email_reply_to'];

    /**
     * Sender values of an imported tournament, checked as the editor checks them: one that fails is left
     * empty (the site's setting is used) and named in a warning.
     *
     * @return array{values: array<string, string>, warnings: string[]}
     */
    private static function importSender(array $tournamentData): array
    {
        $values = [];
        foreach (self::SENDER_COLUMNS as $col) {
            $values[$col] = trim(preg_replace('/[\r\n]+/', ' ', is_scalar($tournamentData[$col] ?? null) ? (string) $tournamentData[$col] : ''));
        }
        $checks = [
            'email_from_name' => ['sender name', TournamentSender::nameError($values['email_from_name'])],
            'email_reply_to' => ['Reply-To address', TournamentSender::replyToError($values['email_reply_to'])],
            'email_from' => ['From address', TournamentSender::fromError($values['email_from'], TournamentTable::senderDomains())],
        ];
        $warnings = [];
        foreach ($checks as $col => [$label, $error]) {
            if ($error !== null) {
                $warnings[] = 'The tournament\'s ' . $label . ' "' . $values[$col] . '" was not imported: ' . $error;
                $values[$col] = '';
            }
        }

        return ['values' => $values, 'warnings' => $warnings];
    }

    /**
     * Duplicate a tournament with all its form definitions, fields, and email templates.
     * Field IDs referenced from schedule_config are remapped to the copied fields.
     */
    /**
     * Number of test entries (made in draft, or under such an entry) in a tournament.
     */
    public function countTestEntries(int $tournamentId): int
    {
        $db = $this->getDatabase();

        return (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
                ->where($db->quoteName('is_test') . ' = 1')
        )->loadResult();
    }

    /**
     * Delete every test entry of a tournament, with everything under it.
     *
     * @return int Number of submissions deleted
     */
    public function deleteTestEntries(int $tournamentId): int
    {
        $db = $this->getDatabase();
        $ids = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
                ->where($db->quoteName('is_test') . ' = 1')
        )->loadColumn() ?: [];

        return (new SubmissionTree($db))->delete($ids);
    }

    public function duplicate(int $tournamentId): int|bool
    {
        $db = $this->getDatabase();

        // Load tournament
        $tournament = $this->getItem($tournamentId);
        if (!$tournament || !$tournament->id) {
            $this->setError(Text::_('COM_REGFORMS_GONE_TOURNAMENT'));
            return false;
        }

        $db->transactionStart();

        try {
            // Insert new tournament
            $table = $this->getTable();
            $table->id = null;
            $table->title = $tournament->title . ' (Copy)';
            $table->slug = $tournament->slug . '-copy-' . time();
            $table->notes = $tournament->notes;
            $table->status = 'draft';
            $table->bcc_emails = $tournament->bcc_emails;
            foreach (self::SENDER_COLUMNS as $col) {
                $table->{$col} = (string) ($tournament->{$col} ?? '');
            }
            $table->track_history = (int) ($tournament->track_history ?? 1);
            $table->setup_check = (int) ($tournament->setup_check ?? 1);
            $table->setup_ignored = json_encode(SetupCheck::ignoredKeys($tournament->setup_ignored ?? null));
            $table->created_by = Factory::getApplication()->getIdentity()->id;

            if (!$table->store()) {
                throw new \RuntimeException($table->getError());
            }

            $newTournamentId = $table->id;

            // Duplicate form definitions (two passes: insert, then remap parent_form_id and field refs)
            $formDefs = $this->getFormDefinitions($tournamentId);
            $idMap = [];      // old form def ID => new form def ID
            $fieldIdMap = []; // old field ID => new field ID
            $newTemplates = []; // new email template ID => [column => stored recipient rows] (still the source's field ids)

            foreach ($formDefs as $formDef) {
                $oldFormDefId = $formDef->id;

                $newFormDef = clone $formDef;
                $newFormDef->id = null;
                $newFormDef->tournament_id = $newTournamentId;
                $newFormDef->parent_form_id = null; // remapped in second pass
                $newFormDef->team_field_id = null;  // remapped in second pass

                $db->insertObject('#__regforms_form_definitions', $newFormDef);
                $newFormDefId = $db->insertid();
                $idMap[$oldFormDefId] = $newFormDefId;

                $query = $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName('#__regforms_form_fields'))
                    ->where($db->quoteName('form_definition_id') . ' = ' . (int) $oldFormDefId)
                    ->order($db->quoteName('sort_order') . ' ASC');
                $fields = $db->setQuery($query)->loadObjectList();

                foreach ($fields as $field) {
                    $oldFieldId = (int) $field->id;
                    $field->id = null;
                    $field->form_definition_id = $newFormDefId;
                    $db->insertObject('#__regforms_form_fields', $field);
                    $fieldIdMap[$oldFieldId] = (int) $db->insertid();
                }

                $query = $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName('#__regforms_email_templates'))
                    ->where($db->quoteName('form_definition_id') . ' = ' . (int) $oldFormDefId);
                $emails = $db->setQuery($query)->loadObjectList();

                foreach ($emails as $email) {
                    $email->id = null;
                    $email->form_definition_id = $newFormDefId;
                    $db->insertObject('#__regforms_email_templates', $email);
                    $newTemplates[(int) $db->insertid()] = ['recipient_fields' => (string) $email->recipient_fields,
                        'failure_recipient_fields' => (string) ($email->failure_recipient_fields ?? '')];
                }
            }

            // Second pass: remap parent_form_id and schedule_config field references
            foreach ($formDefs as $formDef) {
                $newId = $idMap[$formDef->id];
                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__regforms_form_definitions'))
                    ->where($db->quoteName('id') . ' = ' . (int) $newId);
                $changed = false;

                if (!empty($formDef->parent_form_id) && isset($idMap[$formDef->parent_form_id])) {
                    $query->set($db->quoteName('parent_form_id') . ' = ' . (int) $idMap[$formDef->parent_form_id]);
                    $changed = true;
                }

                if (!empty($formDef->schedule_config)) {
                    [$config] = self::remapScheduleFieldRefs(json_decode($formDef->schedule_config, true) ?: [], $fieldIdMap);
                    $query->set($db->quoteName('schedule_config') . ' = ' . $db->quote(json_encode($config)));
                    $changed = true;
                }

                if (!empty($formDef->team_field_id) && isset($fieldIdMap[(int) $formDef->team_field_id])) {
                    $query->set($db->quoteName('team_field_id') . ' = ' . (int) $fieldIdMap[(int) $formDef->team_field_id]);
                    $changed = true;
                }

                if ($changed) {
                    $db->setQuery($query)->execute();
                }
            }

            // Recipients and show rules point at the copied fields, like the schedule references
            $this->remapRecipients($newTemplates, $fieldIdMap);
            $this->remapFieldDependencies(array_values($fieldIdMap), $fieldIdMap);

            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            $this->setError('Duplicate failed: ' . $e->getMessage());
            return false;
        }

        return $newTournamentId;
    }

    /**
     * Point the questions that depend on another at the copies: show rules (#6, showWhen.fieldId), Fill from
     * (#79, fillFrom.fieldId) and shared timeslots (Phase 13c, sharedWith). One whose question has no copy keeps 0: the
     * editors flag it; the public form shows the question (a rule) or fills nothing (Fill from). A shared-timeslots
     * question with no copy leaves the list.
     *
     * @param int[] $newFieldIds the copied questions
     * @return array{rules: string[], fills: string[], shared: string[]} labels of the questions whose reference could not be mapped
     */
    private function remapFieldDependencies(array $newFieldIds, array $fieldIdMap): array
    {
        $lost = ['rules' => [], 'fills' => [], 'shared' => []];
        if (!$newFieldIds) {
            return $lost;
        }
        $db = $this->getDatabase();
        $rows = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'label', 'field_config']))
            ->from($db->quoteName('#__regforms_form_fields'))
            ->whereIn($db->quoteName('id'), array_map('intval', $newFieldIds))
            ->where('(' . $db->quoteName('field_config') . ' LIKE ' . $db->quote('%showWhen%')
                . ' OR ' . $db->quoteName('field_config') . ' LIKE ' . $db->quote('%fillFrom%')
                . ' OR ' . $db->quoteName('field_config') . ' LIKE ' . $db->quote('%sharedWith%') . ')'))->loadObjectList() ?: [];
        foreach ($rows as $row) {
            $config = json_decode((string) $row->field_config, true);
            if (!is_array($config)) {
                continue;
            }
            if (is_array($config['showWhen'] ?? null)) {
                $config['showWhen']['fieldId'] = $fieldIdMap[(int) ($config['showWhen']['fieldId'] ?? 0)] ?? 0;
                if (!$config['showWhen']['fieldId']) {
                    $lost['rules'][] = (string) $row->label;
                }
            }
            if (is_array($config['fillFrom'] ?? null)) {
                $config['fillFrom']['fieldId'] = $fieldIdMap[(int) ($config['fillFrom']['fieldId'] ?? 0)] ?? 0;
                if (!$config['fillFrom']['fieldId']) {
                    $lost['fills'][] = (string) $row->label;
                }
            }
            [$config, $lostShared] = SharedSlots::remap($config, $fieldIdMap);
            if ($lostShared) {
                $lost['shared'][] = (string) $row->label;
            }
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_form_fields'))
                ->set($db->quoteName('field_config') . ' = ' . $db->quote(json_encode($config)))
                ->where($db->quoteName('id') . ' = ' . (int) $row->id))->execute();
        }

        return $lost;
    }

    /**
     * Rewrite schedule_config.fieldRefs (*FieldId keys) through an old => new field ID map.
     * References that cannot be mapped are set to 0.
     *
     * The paired questions of the pair settings follow the same map; one with no copy is left out.
     *
     * @return array{0: array, 1: int, 2: int} [config, number of references that could not be mapped, paired questions left out]
     */
    public static function remapScheduleFieldRefs(array $config, array $fieldIdMap): array
    {
        $unmapped = 0;
        [$config, $lostPaired] = PairConfig::remapFieldIds($config, $fieldIdMap);

        foreach (($config['fieldRefs'] ?? []) as $key => $oldId) {
            if (!(int) $oldId) {
                continue;
            }
            if (isset($fieldIdMap[(int) $oldId])) {
                $config['fieldRefs'][$key] = $fieldIdMap[(int) $oldId];
            } else {
                $config['fieldRefs'][$key] = 0;
                $unmapped++;
            }
        }

        return [$config, $unmapped, $lostPaired];
    }

    /**
     * Point the recipients of copied email templates (theirs and their failure notice's) at the copied fields.
     *
     * @param array<int, array<string, string>> $templates new template id => [column => stored recipient rows] (field ids of the source tournament)
     * @param array<int, int>    $fieldIdMap source field id => new field id
     * @return array<int, int> new template id => number of recipients whose field has no copy (kept, flagged)
     */
    private function remapRecipients(array $templates, array $fieldIdMap): array
    {
        $db = $this->getDatabase();
        $unmapped = [];
        foreach ($templates as $templateId => $columns) {
            foreach ($columns as $column => $json) {
                $rows = RecipientFields::decode($json);
                if (!$rows) {
                    continue;
                }
                [$rows, $lost] = RecipientFields::remap($rows, $fieldIdMap);
                if ($lost) {
                    $unmapped[$templateId] = ($unmapped[$templateId] ?? 0) + $lost;
                }
                $stored = RecipientFields::encode($rows);
                $db->setQuery($db->getQuery(true)
                    ->update($db->quoteName('#__regforms_email_templates'))
                    ->set($db->quoteName($column) . ' = ' . ($stored === null ? 'NULL' : $db->quote($stored)))
                    ->where($db->quoteName('id') . ' = ' . (int) $templateId))->execute();
            }
        }

        return $unmapped;
    }

    /**
     * Export a tournament definition (tournament + form definitions + fields + email templates) as a JSON-serializable array.
     * Does NOT include submissions.
     */
    public function exportToJson(int $tournamentId): array|bool
    {
        $db = $this->getDatabase();

        // Load tournament
        $tournament = $this->getItem($tournamentId);
        if (!$tournament || !$tournament->id) {
            $this->setError(Text::_('COM_REGFORMS_GONE_TOURNAMENT'));
            return false;
        }

        $export = [
            'format' => 'com_regforms_tournament',
            // v2: each field carries 'ref' (its source ID) so schedule_config.fieldRefs can be remapped on import
            // v3: email template recipients are [{field_id: <a field's ref>}] (v1/v2 had {field_name: code})
            // v4: the tournament's sender (email_from, email_from_name, email_reply_to) and track_history (missing = 1);
            //     show rules (field_config.showWhen.fieldId, #6), remapped like fieldRefs
            // v5: Fill from (field_config.fillFrom.fieldId, #79), remapped; older files are converted from code matching
            // v6: a division's team field (team_field_ref: a field's ref; missing = none)
            // v7: an email template's fixed addresses (fixed_to, fixed_bcc; missing = none) and BCC recipients
            //     (recipient_fields rows with "bcc": true; missing = To)
            // v8: an email template's Failures and bounces section (failure_enabled, failure_subject, failure_body,
            //     failure_recipient_fields like recipient_fields, failure_fixed_to, failure_fixed_bcc; missing = off, empty)
            // v9: a self-schedule form's pair settings (schedule_config.pairing: pairs of main/alternate team, the paired
            //     questions as field refs, the allowed combinations of times) replace solverConfig.pairings and
            //     pairingRequiredEvents; older files are converted on import (PairConfig::migrateDatabase)
            // v10: shared timeslots (field_config.sharedWith: the other questions' refs), remapped; older files have none
            // v11: a top-level form's relationship_type is 'division' (N50); older files say 'root', read as division
            // v12: the setup check (setup_check, missing = 1; setup_ignored: the ignored warning keys, missing = none)
            // v13: the tournament's admin-only text is "notes"; older files call it "description"; v14: forms' notes
            'version' => '14',
            'exported' => (new \DateTime())->format('Y-m-d\TH:i:s'),
            'tournament' => [
                'title' => $tournament->title,
                'slug' => $tournament->slug,
                'notes' => (string) ($tournament->notes ?? ''),
                'status' => $tournament->status,
                'bcc_emails' => $tournament->bcc_emails,
                'email_from' => (string) ($tournament->email_from ?? ''),
                'email_from_name' => (string) ($tournament->email_from_name ?? ''),
                'email_reply_to' => (string) ($tournament->email_reply_to ?? ''),
                'track_history' => (int) ($tournament->track_history ?? 1),
                'setup_check' => (int) ($tournament->setup_check ?? 1),
                'setup_ignored' => SetupCheck::ignoredKeys($tournament->setup_ignored ?? null),
            ],
            'form_definitions' => [],
        ];

        // Load all form definitions
        $formDefs = $this->getFormDefinitions($tournamentId);

        // Build an ID-to-index map so we can reference parents by index
        $idToIndex = [];
        foreach (array_values($formDefs) as $index => $fd) {
            $idToIndex[$fd->id] = $index;
        }

        foreach ($formDefs as $fd) {
            $formDefExport = [
                'title' => $fd->title,
                'display_title' => (string) ($fd->display_title ?? ''),
                'code' => $fd->code,
                'description' => $fd->description,
                'notes' => (string) ($fd->notes ?? ''),
                'relationship_type' => $fd->relationship_type,
                'sort_order' => (int) $fd->sort_order,
                'max_instances' => (int) $fd->max_instances,
                'schedule_config' => $fd->schedule_config ? json_decode($fd->schedule_config, true) : null,
                'team_field_ref' => !empty($fd->team_field_id) ? (int) $fd->team_field_id : null,
                'parent_index' => (!empty($fd->parent_form_id) && isset($idToIndex[$fd->parent_form_id]))
                    ? $idToIndex[$fd->parent_form_id]
                    : null,
                'fields' => [],
                'email_templates' => [],
            ];

            // Load fields
            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $fd->id)
                ->order($db->quoteName('sort_order') . ' ASC');
            $fields = $db->setQuery($query)->loadObjectList();

            foreach ($fields as $field) {
                $formDefExport['fields'][] = [
                    'ref' => (int) $field->id,
                    'field_type' => $field->field_type,
                    'label' => $field->label,
                    'name' => $field->name,
                    'help_text' => $field->help_text,
                    'required' => (int) $field->required,
                    'options' => $field->options ? json_decode($field->options, true) : null,
                    'validation_rules' => $field->validation_rules ? json_decode($field->validation_rules, true) : null,
                    'field_config' => $field->field_config ? json_decode($field->field_config, true) : null,
                    'sort_order' => (int) $field->sort_order,
                ];
            }

            // Load email templates
            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__regforms_email_templates'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $fd->id);
            $emails = $db->setQuery($query)->loadObjectList();

            foreach ($emails as $email) {
                $formDefExport['email_templates'][] = [
                    'event' => $email->event,
                    'subject' => $email->subject,
                    'body' => $email->body,
                    'recipient_fields' => $email->recipient_fields ? json_decode($email->recipient_fields, true) : null,
                    'fixed_to' => (string) ($email->fixed_to ?? ''),
                    'fixed_bcc' => (string) ($email->fixed_bcc ?? ''),
                    'enabled' => (int) $email->enabled,
                    'failure_enabled' => (int) ($email->failure_enabled ?? 0),
                    'failure_subject' => (string) ($email->failure_subject ?? ''),
                    'failure_body' => (string) ($email->failure_body ?? ''),
                    'failure_recipient_fields' => !empty($email->failure_recipient_fields) ? json_decode($email->failure_recipient_fields, true) : null,
                    'failure_fixed_to' => (string) ($email->failure_fixed_to ?? ''),
                    'failure_fixed_bcc' => (string) ($email->failure_fixed_bcc ?? ''),
                ];
            }

            $export['form_definitions'][] = $formDefExport;
        }

        return $export;
    }

    /**
     * Import a tournament definition from a JSON array (as produced by exportToJson).
     * Creates a new draft tournament with all form definitions, fields, and email templates,
     * in one transaction. Warnings (e.g. unmappable schedule field references) go to $importWarnings.
     */
    public function importFromJson(array $data): int|bool
    {
        $this->importWarnings = [];

        // Validate format
        if (empty($data['format']) || $data['format'] !== 'com_regforms_tournament') {
            $this->setError('Invalid file format. Expected a com_regforms tournament export.');
            return false;
        }

        if (empty($data['tournament']) || empty($data['form_definitions']) || !is_array($data['form_definitions'])) {
            $this->setError('Invalid export data: missing tournament or form_definitions.');
            return false;
        }

        // Relationship types: files before v11 call a division 'root' (N50); anything else unknown is refused
        foreach ($data['form_definitions'] as $i => $fdData) {
            $rel = $fdData['relationship_type'] ?? 'division';
            if ($rel === 'root' && (int) ($data['version'] ?? 1) < 11) {
                $rel = 'division';
            }
            if (!in_array($rel, ['division', 'sub_form', 'linked'], true)) {
                $this->setError('Import failed: form "' . ($fdData['title'] ?? '') . '" has the relationship type "' . $rel
                    . '"; it must be division, sub_form or linked. Fix the file and import it again.');
                return false;
            }
            $data['form_definitions'][$i]['relationship_type'] = $rel;
        }

        // Question types: only those the editor offers (P23: a Rating question is refused; Scale is the nearest type)
        $types = FormfieldModel::getFieldTypes();
        foreach ($data['form_definitions'] as $fdData) {
            foreach (is_array($fdData['fields'] ?? null) ? $fdData['fields'] : [] as $fieldData) {
                $type = (string) ($fieldData['field_type'] ?? 'TEXT');
                if (!isset($types[$type])) {
                    $this->setError(Text::sprintf('COM_REGFORMS_Q_TYPE_IMPORT_REFUSED', $fdData['title'] ?? '', $fieldData['label'] ?? '', $type));
                    return false;
                }
            }
        }

        // Block-event team lists and passing times are checked as the editors check them: a bad file is refused, not stored
        foreach ($data['form_definitions'] as $fdData) {
            $blockEvents = is_array($fdData['schedule_config']['blockEvents'] ?? null) ? $fdData['schedule_config']['blockEvents'] : [];
            if ($errors = TeamList::blockEventErrors($blockEvents)) {
                $this->setError('Import failed: form "' . ($fdData['title'] ?? '') . '", block schedule team lists: ' . implode(' ', $errors) . ' Fix the file and import it again.');
                return false;
            }
            $passing = ScheduleEvents::blockEventPassingErrors($blockEvents);
            // A multi-column question's table is checked as the field editor checks it
            foreach (is_array($fdData['fields'] ?? null) ? $fdData['fields'] : [] as $field) {
                if (($field['field_type'] ?? '') !== MultiColumn::TYPE) continue;
                if ($errors = MultiColumn::problems(MultiColumn::table(is_array($field['field_config'] ?? null) ? $field['field_config'] : (string) ($field['field_config'] ?? '')))) {
                    $this->setError('Import failed: form "' . ($fdData['title'] ?? '') . '", question "' . ($field['label'] ?? '') . '": ' . implode(' ', $errors) . ' Fix the file and import it again.');
                    return false;
                }
            }
            foreach (is_array($fdData['fields'] ?? null) ? $fdData['fields'] : [] as $field) {
                if (($field['field_type'] ?? '') !== 'SCHEDULE') continue;
                $config = is_array($field['field_config'] ?? null) ? $field['field_config'] : json_decode((string) ($field['field_config'] ?? ''), true);
                if ($error = ScheduleEvents::passingTimeError(is_array($config) ? ($config['passingTime'] ?? 0) : 0, 'Field "' . ($field['label'] ?? '') . '"')) {
                    $passing[] = $error;
                }
                if ($error = ScheduleEvents::timePreferenceError(is_array($config) ? ($config['timePreference'] ?? null) : null, 'Field "' . ($field['label'] ?? '') . '"')) {
                    $passing[] = $error;
                }
            }
            if ($passing) {
                $this->setError('Import failed: form "' . ($fdData['title'] ?? '') . '": ' . implode(' ', $passing) . ' Fix the file and import it again.');
                return false;
            }
        }

        $db = $this->getDatabase();
        $tournamentData = $data['tournament'];
        $now = (new \DateTime())->format('Y-m-d H:i:s');

        // Ensure unique slug
        $baseSlug = $tournamentData['slug'] ?? 'imported';
        $slug = $baseSlug;
        $counter = 1;
        while ($this->slugExists($slug)) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        $db->transactionStart();

        try {
            $table = $this->getTable();
            $table->id = null;
            $table->title = ($tournamentData['title'] ?? 'Imported Tournament') . ' (Import)';
            $table->slug = $slug;
            $table->notes = (string) ($tournamentData['notes'] ?? ((int) ($data['version'] ?? 1) < 13 ? ($tournamentData['description'] ?? '') : ''));
            $table->status = 'draft'; // Always import as draft
            $table->bcc_emails = $tournamentData['bcc_emails'] ?? '';
            // Sender (v4; older files have none). A value this site cannot use is left out, with a warning
            $sender = self::importSender($tournamentData);
            foreach (self::SENDER_COLUMNS as $col) {
                $table->{$col} = $sender['values'][$col];
            }
            array_push($this->importWarnings, ...$sender['warnings']);
            // Answer history (#81): on unless the file says off
            $table->track_history = (isset($tournamentData['track_history']) && !(int) $tournamentData['track_history']) ? 0 : 1;
            // Setup check (v12): on unless the file says off; ignored warnings as listed (invalid keys dropped)
            $table->setup_check = (isset($tournamentData['setup_check']) && !(int) $tournamentData['setup_check']) ? 0 : 1;
            $table->setup_ignored = json_encode(SetupCheck::ignoredKeys(json_encode($tournamentData['setup_ignored'] ?? [])));
            $table->created_by = Factory::getApplication()->getIdentity()->id;

            if (!$table->store()) {
                throw new \RuntimeException($table->getError());
            }

            $newTournamentId = $table->id;
            $indexToNewId = [];
            $fieldIdMap = []; // exported field ref => new field ID
            $newFieldIds = [];
            $newTemplates = []; // new email template ID => [column => recipient rows as in the file]
            $newFieldForm = []; // new field ID => [index of its form in the file, field type]

            foreach ($data['form_definitions'] as $index => $fdData) {
                $fdObj = (object) [
                    'tournament_id' => $newTournamentId,
                    'parent_form_id' => null, // remapped in second pass
                    'relationship_type' => $fdData['relationship_type'],
                    'title' => $fdData['title'] ?? '',
                    'display_title' => trim((string) ($fdData['display_title'] ?? '')),
                    'code' => $fdData['code'] ?? '',
                    'description' => $fdData['description'] ?? '',
                    'notes' => (string) ($fdData['notes'] ?? ''),
                    'sort_order' => $fdData['sort_order'] ?? 0,
                    'max_instances' => $fdData['max_instances'] ?? 1,
                    'schedule_config' => null, // remapped in second pass
                    'created' => $now,
                    'modified' => $now,
                ];

                $db->insertObject('#__regforms_form_definitions', $fdObj);
                $newFormDefId = $db->insertid();
                $indexToNewId[$index] = $newFormDefId;

                foreach (($fdData['fields'] ?? []) as $fieldData) {
                    $fieldObj = (object) [
                        'form_definition_id' => $newFormDefId,
                        'field_type' => $fieldData['field_type'] ?? 'TEXT',
                        'label' => $fieldData['label'] ?? '',
                        'name' => $fieldData['name'] ?? '',
                        'help_text' => $fieldData['help_text'] ?? '',
                        'required' => $fieldData['required'] ?? 0,
                        'options' => !empty($fieldData['options']) ? json_encode($fieldData['options']) : null,
                        'validation_rules' => !empty($fieldData['validation_rules']) ? json_encode($fieldData['validation_rules']) : null,
                        'field_config' => !empty($fieldData['field_config']) ? json_encode($fieldData['field_config']) : null,
                        'sort_order' => $fieldData['sort_order'] ?? 0,
                        'created' => $now,
                        'modified' => $now,
                    ];

                    $db->insertObject('#__regforms_form_fields', $fieldObj);
                    $newFieldIds[] = (int) $db->insertid();
                    $newFieldForm[(int) $db->insertid()] = [$index, $fieldObj->field_type];
                    if (isset($fieldData['ref'])) {
                        $fieldIdMap[(int) $fieldData['ref']] = (int) $db->insertid();
                    }
                }

                foreach (($fdData['email_templates'] ?? []) as $emailData) {
                    // Fixed addresses (v7), checked as the editor checks them: an entry that is not an address is left out
                    $fixed = [];
                    foreach (['fixed_to' => 'fixed To', 'fixed_bcc' => 'fixed BCC', 'failure_fixed_to' => 'failure notice fixed To',
                        'failure_fixed_bcc' => 'failure notice fixed BCC'] as $column => $header) {
                        $list = is_scalar($emailData[$column] ?? null) ? (string) $emailData[$column] : '';
                        if ($invalid = AddressList::invalid($list)) {
                            $this->importWarnings[] = 'Email template "' . ($emailData['subject'] ?? '') . '": ' . $header . ' address "'
                                . implode('", "', $invalid) . '" was not imported: not a valid email address.';
                        }
                        $fixed[$column] = AddressList::normalise($list);
                    }
                    // Failures and bounces (v8; older files: off). On only when it can be sent: subject, body and a To
                    $failureRecipients = !empty($emailData['failure_recipient_fields']) && is_array($emailData['failure_recipient_fields'])
                        ? json_encode($emailData['failure_recipient_fields']) : null;
                    $failureOn = !empty($emailData['failure_enabled']);
                    $failureComplete = trim((string) ($emailData['failure_subject'] ?? '')) !== '' && trim((string) ($emailData['failure_body'] ?? '')) !== ''
                        && ($fixed['failure_fixed_to'] !== null || array_filter(RecipientFields::decode($failureRecipients), fn ($r) => !$r['bcc']));
                    if ($failureOn && !$failureComplete) {
                        $failureOn = false;
                        $this->importWarnings[] = 'Email template "' . ($emailData['subject'] ?? '') . '": its failure notice was turned off: '
                            . 'it needs a subject, a body and a To recipient. Complete it in the template editor.';
                    }
                    $emailObj = (object) [
                        'form_definition_id' => $newFormDefId,
                        'event' => $emailData['event'] ?? 'on_submit',
                        'subject' => $emailData['subject'] ?? '',
                        'body' => $emailData['body'] ?? '',
                        'recipient_fields' => !empty($emailData['recipient_fields']) ? json_encode($emailData['recipient_fields']) : null,
                        'fixed_to' => $fixed['fixed_to'],
                        'fixed_bcc' => $fixed['fixed_bcc'],
                        'enabled' => $emailData['enabled'] ?? 1,
                        'failure_enabled' => (int) $failureOn,
                        'failure_subject' => mb_substr((string) ($emailData['failure_subject'] ?? ''), 0, 255),
                        'failure_body' => (string) ($emailData['failure_body'] ?? ''),
                        'failure_recipient_fields' => $failureRecipients,
                        'failure_fixed_to' => $fixed['failure_fixed_to'],
                        'failure_fixed_bcc' => $fixed['failure_fixed_bcc'],
                        'created' => $now,
                        'modified' => $now,
                    ];

                    $db->insertObject('#__regforms_email_templates', $emailObj);
                    $newTemplates[(int) $db->insertid()] = ['recipient_fields' => (string) $emailObj->recipient_fields,
                        'failure_recipient_fields' => (string) $emailObj->failure_recipient_fields];
                }
            }

            // Second pass: remap parent_form_id and schedule_config field references
            foreach ($data['form_definitions'] as $index => $fdData) {
                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__regforms_form_definitions'))
                    ->where($db->quoteName('id') . ' = ' . (int) $indexToNewId[$index]);
                $changed = false;

                if (isset($fdData['parent_index']) && isset($indexToNewId[$fdData['parent_index']])) {
                    $query->set($db->quoteName('parent_form_id') . ' = ' . (int) $indexToNewId[$fdData['parent_index']]);
                    $changed = true;
                }

                // Team field (v6): a one-choice question of this division (TeamField), else left unset with a warning
                if (!empty($fdData['team_field_ref']) && $fdData['relationship_type'] === 'division') {
                    $teamFieldId = $fieldIdMap[(int) $fdData['team_field_ref']] ?? 0;
                    if ($teamFieldId && ($newFieldForm[$teamFieldId][0] ?? null) === $index
                        && in_array($newFieldForm[$teamFieldId][1], TeamField::TYPES, true)) {
                        $query->set($db->quoteName('team_field_id') . ' = ' . $teamFieldId);
                        $changed = true;
                    } else {
                        $this->importWarnings[] = 'Form "' . ($fdData['title'] ?? '') . '": its team field is not a Dropdown or Radio (single select) question of the form in the file. Choose it in the form\'s settings.';
                    }
                }

                if (!empty($fdData['schedule_config']) && is_array($fdData['schedule_config'])) {
                    [$config, $unmapped, $lostPaired] = self::remapScheduleFieldRefs($fdData['schedule_config'], $fieldIdMap);
                    if ($lostPaired) {
                        $this->importWarnings[] = 'Form "' . ($fdData['title'] ?? '') . '": ' . $lostPaired
                            . ' paired question(s) are not in the file and were left out of its pair settings.';
                    }
                    if ($unmapped) {
                        $this->importWarnings[] = 'Form "' . ($fdData['title'] ?? '') . '": ' . $unmapped
                            . ' schedule field reference(s) could not be mapped (file exported before v2). Re-select them in the form\'s schedule settings.';
                    }
                    $query->set($db->quoteName('schedule_config') . ' = ' . $db->quote(json_encode($config)));
                    $changed = true;
                }

                if ($changed) {
                    $db->setQuery($query)->execute();
                }
            }

            // Recipients: v3 files carry field ids (remapped to the new fields); v1/v2 files carry field codes,
            // resolved here within each template's form and its ancestors. Neither is dropped when it cannot be.
            $subject = fn (int $templateId) => (string) $db->setQuery($db->getQuery(true)
                ->select($db->quoteName('subject'))->from($db->quoteName('#__regforms_email_templates'))
                ->where($db->quoteName('id') . ' = ' . $templateId))->loadResult();
            foreach ($this->remapRecipients($newTemplates, $fieldIdMap) as $templateId => $count) {
                $this->importWarnings[] = 'Email template "' . $subject($templateId) . '": ' . $count
                    . ' recipient(s) point at fields that are not in the file. They are kept as flagged recipients; choose their fields in the template editor.';
            }
            $lost = $this->remapFieldDependencies($newFieldIds, $fieldIdMap);
            foreach ($lost['rules'] as $label) {
                $this->importWarnings[] = 'Question "' . $label . '": its show rule depends on a question that is not in the file. '
                    . 'It is kept, flagged; choose its question in the field editor (until then the question is always shown).';
            }
            foreach ($lost['fills'] as $label) {
                $this->importWarnings[] = 'Question "' . $label . '": the question it fills from is not in the file. '
                    . 'It is kept, flagged; choose it in the field editor (until then nothing is filled in).';
            }
            foreach ($lost['shared'] as $label) {
                $this->importWarnings[] = 'Question "' . $label . '": it shares its timeslots with a question that is not in the file. '
                    . 'That question was left out of its shared timeslots.';
            }
            // Shared timeslots as the field editor keeps them: both ways, the same timeslots and length, the editor's rules
            $snapshot = SharedSlots::snapshot($db, (int) $newTournamentId);
            if ($problems = SharedSlots::consistency($snapshot['fields'], $snapshot['forms'])) {
                throw new \RuntimeException(implode(' ', $problems) . ' Fix the file and import it again.');
            }
            // Files before format 9 kept pairs under solverConfig: convert as an update does
            if ((int) ($data['version'] ?? 1) < 9) {
                foreach (PairConfig::migrateDatabase($db, (int) $newTournamentId)['dropped'] as $line) {
                    $this->importWarnings[] = $line;
                }
            }
            // Files before format 5 had no Fill from: linked forms were filled by field code. Convert as an update does.
            if ((int) ($data['version'] ?? 1) < 5) {
                foreach (FillFrom::migrateDatabase($db, (int) $newTournamentId)['mismatch'] as $line) {
                    $this->importWarnings[] = $line;
                }
            }
            foreach (RecipientFields::migrateDatabase($db, (int) $newTournamentId)['missing'] as $lost) {
                $this->importWarnings[] = 'Email template "' . $subject($lost['template']) . '": recipient "' . $lost['code']
                    . '" matches no field of its form or a form it is attached to. It is kept as a flagged recipient; choose a field in the template editor.';
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            $this->setError('Import failed: ' . $e->getMessage());
            return false;
        }

        return $newTournamentId;
    }

    /**
     * Check if a slug already exists in the tournaments table.
     */
    protected function slugExists(string $slug): bool
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('slug') . ' = ' . $db->quote($slug));
        return (int) $db->setQuery($query)->loadResult() > 0;
    }
}
