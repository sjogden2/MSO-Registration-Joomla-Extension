<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Administrator\Service\FormRoles;
use Joomla\Component\Regforms\Site\Service\MultiColumn;

class FormdefinitionModel extends AdminModel
{
    protected $text_prefix = 'COM_REGFORMS_FORMDEFINITION';

    public function getTable($name = 'Formdefinition', $prefix = 'Administrator', $options = [])
    {
        return parent::getTable($name, $prefix, $options);
    }

    public function getForm($data = [], $loadData = true): Form|bool
    {
        $form = $this->loadForm('com_regforms.formdefinition', 'formdefinition', ['control' => 'jform', 'load_data' => $loadData]);

        if (empty($form)) {
            return false;
        }

        return $form;
    }

    /** The posted questions order (N25), handed to the table, which checks and writes it in the same save. */
    private ?array $postedOrder = null;

    public function save($data)
    {
        $this->postedOrder = isset($data['field_order']) && is_array($data['field_order']) ? array_values($data['field_order']) : null;
        unset($data['field_order']);
        // P13: Self-scheduling No removes the schedule configuration (the save dialog said so first: SaveImpact::form)
        if (array_key_exists('self_scheduling', $data) && !(int) $data['self_scheduling']) {
            $data['schedule_config'] = '';
        }
        unset($data['self_scheduling']);

        return parent::save($data);
    }

    protected function prepareTable($table)
    {
        parent::prepareTable($table);
        $table->setPostedOrder($this->postedOrder);
    }

    /**
     * A new form's starting values from the Add menu's preset (N51, FormRoles::PRESETS), or null: relationship_type,
     * title, schedule_config (self-scheduling: on, with each field reference that exactly one question fits), label.
     */
    public function presetDefaults(): ?array
    {
        $input = Factory::getApplication()->getInput();
        $preset = FormRoles::PRESETS[$input->getCmd('preset', '')] ?? null;
        if ($preset === null || $input->getInt('id', 0)) {
            return null;
        }
        $out = ['relationship_type' => $preset['relationship_type'], 'title' => Text::_($preset['title']), 'label' => Text::_($preset['label']), 'schedule_config' => null];
        if ($input->getCmd('preset') === 'self_scheduling') {
            $out['schedule_config'] = json_encode(['variant' => 'single_select',
                'fieldRefs' => $this->presetFieldRefs($input->getInt('tournament_id', 0), $input->getInt('parent_form_id', 0)),
                'blockEvents' => []]);
        }

        return $out;
    }

    /**
     * Field references for a new self-scheduling form attached to $parentId: the division's team field as Team Number,
     * and the one Text / Checkboxes question of the division's Students forms as Student Name / Student Events. A
     * reference no question or several fit stays 0 (the setup check names it).
     */
    private function presetFieldRefs(int $tournamentId, int $parentId): array
    {
        $db = $this->getDatabase();
        $forms = $db->setQuery($db->getQuery(true)
            ->select(['id', 'parent_form_id', 'relationship_type', 'schedule_config', 'team_field_id'])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId))->loadObjectList('id') ?: [];
        $division = $parentId;
        for ($i = 0; $division && isset($forms[$division]) && $forms[$division]->relationship_type !== 'division' && $i < 50; $i++) {
            $division = (int) $forms[$division]->parent_form_id;
        }
        $refs = ['teamNumberFieldId' => 0, 'studentNameFieldId' => 0, 'studentEventsFieldId' => 0];
        if (!$division || !isset($forms[$division])) {
            return $refs;
        }
        $refs['teamNumberFieldId'] = (int) $forms[$division]->team_field_id;
        $roles = FormRoles::of(array_values($forms));
        $students = array_keys(array_filter($roles, fn ($role, $id) => $role === 'students' && (int) $forms[$id]->parent_form_id === $division, ARRAY_FILTER_USE_BOTH));
        if ($students) {
            $byType = [];
            foreach ($db->setQuery($db->getQuery(true)->select(['id', 'field_type'])->from($db->quoteName('#__regforms_form_fields'))
                ->whereIn($db->quoteName('form_definition_id'), $students))->loadObjectList() ?: [] as $f) {
                $byType[$f->field_type][] = (int) $f->id;
            }
            $one = fn (string $type) => count($byType[$type] ?? []) === 1 ? $byType[$type][0] : 0;
            $refs['studentNameFieldId'] = $one('TEXT');
            $refs['studentEventsFieldId'] = $one('CHECKBOX');
        }

        return $refs;
    }

    protected function loadFormData(): mixed
    {
        $data = Factory::getApplication()->getUserState('com_regforms.edit.formdefinition.data', []);

        if (empty($data)) {
            $data = $this->getItem();
            // A new form from an Add-menu preset (N51)
            if (is_object($data) && empty($data->id) && ($preset = $this->presetDefaults())) {
                $data->relationship_type = $preset['relationship_type'];
                $data->title = $preset['title'];
                $data->schedule_config = $preset['schedule_config'];
            }
        }

        $input = Factory::getApplication()->getInput();

        // P13: the Self-scheduling switch shows whether the form has a schedule configuration
        if (is_object($data)) {
            $data->self_scheduling = trim((string) ($data->schedule_config ?? '')) !== '' ? 1 : 0;
        } elseif (is_array($data) && !isset($data['self_scheduling'])) {
            $data['self_scheduling'] = trim((string) ($data['schedule_config'] ?? '')) !== '' ? 1 : 0;
        }

        // For new items, pull context from the URL
        if (is_object($data)) {
            if (empty($data->tournament_id)) {
                $data->tournament_id = $input->getInt('tournament_id', 0);
            }
            if (empty($data->parent_form_id)) {
                $data->parent_form_id = $input->getInt('parent_form_id', 0) ?: null;
            }
            if (empty($data->relationship_type) || $data->relationship_type === 'division') {
                $rt = $input->getString('relationship_type', '');
                if ($rt) {
                    $data->relationship_type = $rt;
                }
            }
        } elseif (is_array($data)) {
            if (empty($data['tournament_id'])) {
                $data['tournament_id'] = $input->getInt('tournament_id', 0);
            }
            if (empty($data['parent_form_id'])) {
                $data['parent_form_id'] = $input->getInt('parent_form_id', 0) ?: null;
            }
            if (empty($data['relationship_type']) || $data['relationship_type'] === 'division') {
                $rt = $input->getString('relationship_type', '');
                if ($rt) {
                    $data['relationship_type'] = $rt;
                }
            }
        }

        return $data;
    }

    /**
     * Get all fields for this form definition, ordered by sort_order.
     */
    public function getFields(int $formDefinitionId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDefinitionId)
            ->order([$db->quoteName('sort_order') . ' ASC', $db->quoteName('id') . ' ASC']);

        $fields = $db->setQuery($query)->loadObjectList() ?: [];

        // Decode JSON fields
        foreach ($fields as &$field) {
            $field->options = json_decode($field->options ?? 'null', true);
            $field->validation_rules = json_decode($field->validation_rules ?? 'null', true);
            $field->field_config = json_decode($field->field_config ?? 'null', true);
        }

        return $fields;
    }

    /**
     * Get email templates for this form definition.
     */
    public function getEmailTemplates(int $formDefinitionId): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDefinitionId);

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Get other form definitions in the same tournament (for parent_form_id dropdown).
     */
    public function getOtherFormDefinitions(int $tournamentId, ?int $excludeId = null): array
    {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('title'), $db->quoteName('relationship_type'), $db->quoteName('parent_form_id'), $db->quoteName('schedule_config')])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->order($db->quoteName('sort_order') . ' ASC');

        if ($excludeId) {
            $query->where($db->quoteName('id') . ' != ' . (int) $excludeId);
        }

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Get all fields in the tournament grouped by form definition, for field-ref dropdowns.
     * Returns array of objects: [{formId, formTitle, relationshipType, fields: [{id, label, name, field_type}]}]
     */
    /**
     * The choices of every choice field of a tournament, for the schedule event-name dropdowns:
     * field id => ['label' => …, 'options' => [string]].
     */
    public function getChoiceFieldOptions(int $tournamentId): array
    {
        $db = $this->getDatabase();
        $rows = $db->setQuery($db->getQuery(true)
            ->select(['ff.id', 'ff.label', 'ff.options'])
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON fd.id = ff.form_definition_id')
            ->where('fd.tournament_id = ' . $tournamentId)
            ->whereIn('ff.field_type', ['MULTIPLE_CHOICE', 'CHECKBOX', 'LIST', 'RANK'], \Joomla\Database\ParameterType::STRING))->loadObjectList() ?: [];
        $out = [];
        foreach ($rows as $row) {
            $options = json_decode((string) $row->options, true);
            $out[(int) $row->id] = ['label' => (string) $row->label, 'options' => is_array($options) ? array_values(array_map('strval', $options)) : []];
        }

        return $out;
    }

    /**
     * The rows of the tournament's multi-column questions, for picking teams in the schedule settings (Phase 13b step 4):
     * field id => [['key' => the key column's value, 'text' => the row as shown], …] in table order.
     */
    public function getTeamRows(int $tournamentId): array
    {
        $db = $this->getDatabase();
        $out = [];
        foreach ($db->setQuery($db->getQuery(true)
            ->select(['ff.id', 'ff.field_config'])
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON fd.id = ff.form_definition_id')
            ->where('fd.tournament_id = ' . $tournamentId)
            ->where('ff.field_type = ' . $db->quote(MultiColumn::TYPE)))->loadObjectList() ?: [] as $row) {
            $out[(int) $row->id] = array_map(fn ($c) => ['key' => $c['value'], 'text' => $c['text']], MultiColumn::choices(MultiColumn::table($row->field_config)));
        }

        return $out;
    }

    public function getAllTournamentFields(int $tournamentId): array
    {
        $db = $this->getDatabase();

        // Get all form definitions in the tournament
        $query = $db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('title'), $db->quoteName('relationship_type')])
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . (int) $tournamentId)
            ->order($db->quoteName('sort_order') . ' ASC');

        $forms = $db->setQuery($query)->loadObjectList() ?: [];

        if (empty($forms)) {
            return [];
        }

        $formIds = array_column($forms, 'id');

        // Get all fields for these forms
        $query = $db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('form_definition_id'), $db->quoteName('label'), $db->quoteName('name'), $db->quoteName('field_type')])
            ->from($db->quoteName('#__regforms_form_fields'))
            ->whereIn($db->quoteName('form_definition_id'), $formIds)
            ->order($db->quoteName('sort_order') . ' ASC');

        $allFields = $db->setQuery($query)->loadObjectList() ?: [];

        // Group fields by form_definition_id
        $fieldsByForm = [];
        foreach ($allFields as $field) {
            $fieldsByForm[(int) $field->form_definition_id][] = $field;
        }

        $result = [];
        foreach ($forms as $form) {
            $result[] = (object) [
                'formId' => (int) $form->id,
                'formTitle' => $form->title,
                'relationshipType' => $form->relationship_type,
                'fields' => $fieldsByForm[(int) $form->id] ?? [],
            ];
        }

        return $result;
    }

    /**
     * Convert form definition + fields to the JSON structure expected by the frontend renderer.
     */
    public function toRendererJson(int $formDefinitionId, ?string $fkValue = null, ?array $existingData = null): array
    {
        $db = $this->getDatabase();

        $formDef = $this->getItem($formDefinitionId);
        if (!$formDef || !$formDef->id) {
            return [];
        }

        $fields = $this->getFields($formDefinitionId);
        $questions = [];

        // Add FK field if this form has a parent (sub_form or linked)
        if (!empty($formDef->parent_form_id)) {
            $questions[] = [
                'type' => 'UUID-FK',
                'title' => 'Parent Submission',
                'index' => 'fk',
                'required' => true,
                'answer' => $fkValue,
            ];
        }

        // Add timestamp for divisions and linked forms
        if (in_array($formDef->relationship_type, ['division', 'linked'])) {
            $questions[] = [
                'type' => 'TIMESTAMP',
                'title' => 'Timestamp',
                'index' => 'timestamp',
                'required' => true,
            ];
        }

        // Add user-defined fields
        foreach ($fields as $index => $field) {
            $q = [
                'type' => $field->field_type,
                'title' => $field->label,
                'helpText' => $field->help_text ?? '',
                'index' => $index,
                'required' => (bool) $field->required,
                'fieldId' => $field->id,
            ];

            // Pre-fill from existing data
            if ($existingData && isset($existingData[$field->name])) {
                $q['answer'] = $existingData[$field->name];
            }

            // Add type-specific properties
            if (!empty($field->options)) {
                $q['options'] = $field->options;
            }

            $config = $field->field_config ?? [];
            if (!empty($config['columns'])) $q['columns'] = $config['columns'];
            if (!empty($config['rows'])) $q['rows'] = $config['rows'];
            if (isset($config['min'])) $q['min'] = $config['min'];
            if (isset($config['max'])) $q['max'] = $config['max'];
            if (!empty($config['scaleLabelLow'])) $q['scaleLabelLow'] = $config['scaleLabelLow'];
            if (!empty($config['scaleLabelHigh'])) $q['scaleLabelHigh'] = $config['scaleLabelHigh'];
            if (!empty($config['mediaUrl'])) $q['mediaUrl'] = $config['mediaUrl'];

            $questions[] = $q;
        }

        return [
            'formTitle' => $formDef->title,
            'formDescription' => $formDef->description ?? '',
            'formDefinitionId' => $formDef->id,
            'relationshipType' => $formDef->relationship_type,
            'questions' => $questions,
        ];
    }
}
