<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Factory;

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
            ->order($db->quoteName('sort_order') . ' ASC');

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Duplicate a tournament with all its form definitions, fields, and email templates.
     */
    public function duplicate(int $tournamentId): int|bool
    {
        $db = $this->getDatabase();

        // Load tournament
        $tournament = $this->getItem($tournamentId);
        if (!$tournament || !$tournament->id) {
            $this->setError('Tournament not found.');
            return false;
        }

        // Insert new tournament
        $table = $this->getTable();
        $table->id = null;
        $table->title = $tournament->title . ' (Copy)';
        $table->slug = $tournament->slug . '-copy-' . time();
        $table->description = $tournament->description;
        $table->status = 'draft';
        $table->bcc_emails = $tournament->bcc_emails;
        $table->created_by = Factory::getApplication()->getIdentity()->id;

        if (!$table->store()) {
            $this->setError($table->getError());
            return false;
        }

        $newTournamentId = $table->id;

        // Duplicate form definitions (two passes: insert, then remap parent_form_id)
        $formDefs = $this->getFormDefinitions($tournamentId);
        $idMap = []; // old ID => new ID

        // First pass: insert all form definitions
        foreach ($formDefs as $formDef) {
            $oldFormDefId = $formDef->id;

            $newFormDef = clone $formDef;
            $newFormDef->id = null;
            $newFormDef->tournament_id = $newTournamentId;
            $newFormDef->parent_form_id = null; // will remap in second pass

            $db->insertObject('#__regforms_form_definitions', $newFormDef);
            $newFormDefId = $db->insertid();
            $idMap[$oldFormDefId] = $newFormDefId;

            // Duplicate fields
            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $oldFormDefId)
                ->order($db->quoteName('sort_order') . ' ASC');
            $fields = $db->setQuery($query)->loadObjectList();

            foreach ($fields as $field) {
                $field->id = null;
                $field->form_definition_id = $newFormDefId;
                $db->insertObject('#__regforms_form_fields', $field);
            }

            // Duplicate email templates
            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__regforms_email_templates'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $oldFormDefId);
            $emails = $db->setQuery($query)->loadObjectList();

            foreach ($emails as $email) {
                $email->id = null;
                $email->form_definition_id = $newFormDefId;
                $db->insertObject('#__regforms_email_templates', $email);
            }
        }

        // Second pass: remap parent_form_id references
        foreach ($formDefs as $formDef) {
            if (!empty($formDef->parent_form_id) && isset($idMap[$formDef->parent_form_id])) {
                $newId = $idMap[$formDef->id];
                $newParentId = $idMap[$formDef->parent_form_id];
                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__regforms_form_definitions'))
                    ->set($db->quoteName('parent_form_id') . ' = ' . (int) $newParentId)
                    ->where($db->quoteName('id') . ' = ' . (int) $newId);
                $db->setQuery($query)->execute();
            }
        }

        return $newTournamentId;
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
            $this->setError('Tournament not found.');
            return false;
        }

        $export = [
            'format' => 'com_regforms_tournament',
            'version' => '1',
            'exported' => (new \DateTime())->format('Y-m-d\TH:i:s'),
            'tournament' => [
                'title' => $tournament->title,
                'slug' => $tournament->slug,
                'description' => $tournament->description,
                'status' => $tournament->status,
                'bcc_emails' => $tournament->bcc_emails,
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
                'code' => $fd->code,
                'description' => $fd->description,
                'relationship_type' => $fd->relationship_type,
                'sort_order' => (int) $fd->sort_order,
                'max_instances' => (int) $fd->max_instances,
                'schedule_config' => $fd->schedule_config ? json_decode($fd->schedule_config, true) : null,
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
                    'field_type' => $field->field_type,
                    'label' => $field->label,
                    'name' => $field->name,
                    'help_text' => $field->help_text,
                    'required' => (int) $field->required,
                    'options' => $field->options ? json_decode($field->options, true) : null,
                    'validation_rules' => $field->validation_rules ? json_decode($field->validation_rules, true) : null,
                    'field_config' => $field->field_config ? json_decode($field->field_config, true) : null,
                    'sort_order' => (int) $field->sort_order,
                    'show_in_results' => (int) $field->show_in_results,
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
                    'enabled' => (int) $email->enabled,
                ];
            }

            $export['form_definitions'][] = $formDefExport;
        }

        return $export;
    }

    /**
     * Import a tournament definition from a JSON array (as produced by exportToJson).
     * Creates a new tournament with all form definitions, fields, and email templates.
     */
    public function importFromJson(array $data): int|bool
    {
        // Validate format
        if (empty($data['format']) || $data['format'] !== 'com_regforms_tournament') {
            $this->setError('Invalid file format. Expected a com_regforms tournament export.');
            return false;
        }

        if (empty($data['tournament']) || empty($data['form_definitions'])) {
            $this->setError('Invalid export data: missing tournament or form_definitions.');
            return false;
        }

        $db = $this->getDatabase();
        $tournamentData = $data['tournament'];

        // Ensure unique slug
        $baseSlug = $tournamentData['slug'] ?? 'imported';
        $slug = $baseSlug;
        $counter = 1;
        while ($this->slugExists($slug)) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        // Insert tournament
        $table = $this->getTable();
        $table->id = null;
        $table->title = ($tournamentData['title'] ?? 'Imported Tournament') . ' (Import)';
        $table->slug = $slug;
        $table->description = $tournamentData['description'] ?? '';
        $table->status = 'draft'; // Always import as draft
        $table->bcc_emails = $tournamentData['bcc_emails'] ?? '';
        $table->created_by = Factory::getApplication()->getIdentity()->id;

        if (!$table->store()) {
            $this->setError($table->getError());
            return false;
        }

        $newTournamentId = $table->id;

        // Insert form definitions (two passes: insert, then remap parent_form_id)
        $indexToNewId = [];

        foreach ($data['form_definitions'] as $index => $fdData) {
            $fdObj = (object) [
                'tournament_id' => $newTournamentId,
                'parent_form_id' => null, // remap in second pass
                'relationship_type' => $fdData['relationship_type'] ?? 'root',
                'title' => $fdData['title'] ?? '',
                'code' => $fdData['code'] ?? '',
                'description' => $fdData['description'] ?? '',
                'sort_order' => $fdData['sort_order'] ?? 0,
                'max_instances' => $fdData['max_instances'] ?? 0,
                'schedule_config' => !empty($fdData['schedule_config']) ? json_encode($fdData['schedule_config']) : null,
                'created' => (new \DateTime())->format('Y-m-d H:i:s'),
                'modified' => (new \DateTime())->format('Y-m-d H:i:s'),
            ];

            $db->insertObject('#__regforms_form_definitions', $fdObj);
            $newFormDefId = $db->insertid();
            $indexToNewId[$index] = $newFormDefId;

            // Insert fields
            if (!empty($fdData['fields'])) {
                foreach ($fdData['fields'] as $fieldData) {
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
                        'show_in_results' => $fieldData['show_in_results'] ?? 0,
                        'created' => (new \DateTime())->format('Y-m-d H:i:s'),
                        'modified' => (new \DateTime())->format('Y-m-d H:i:s'),
                    ];

                    $db->insertObject('#__regforms_form_fields', $fieldObj);
                }
            }

            // Insert email templates
            if (!empty($fdData['email_templates'])) {
                foreach ($fdData['email_templates'] as $emailData) {
                    $emailObj = (object) [
                        'form_definition_id' => $newFormDefId,
                        'event' => $emailData['event'] ?? 'on_submit',
                        'subject' => $emailData['subject'] ?? '',
                        'body' => $emailData['body'] ?? '',
                        'recipient_fields' => !empty($emailData['recipient_fields']) ? json_encode($emailData['recipient_fields']) : null,
                        'enabled' => $emailData['enabled'] ?? 0,
                        'created' => (new \DateTime())->format('Y-m-d H:i:s'),
                        'modified' => (new \DateTime())->format('Y-m-d H:i:s'),
                    ];

                    $db->insertObject('#__regforms_email_templates', $emailObj);
                }
            }
        }

        // Second pass: remap parent_form_id references
        foreach ($data['form_definitions'] as $index => $fdData) {
            if (isset($fdData['parent_index']) && $fdData['parent_index'] !== null && isset($indexToNewId[$fdData['parent_index']])) {
                $newId = $indexToNewId[$index];
                $newParentId = $indexToNewId[$fdData['parent_index']];
                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__regforms_form_definitions'))
                    ->set($db->quoteName('parent_form_id') . ' = ' . (int) $newParentId)
                    ->where($db->quoteName('id') . ' = ' . (int) $newId);
                $db->setQuery($query)->execute();
            }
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
