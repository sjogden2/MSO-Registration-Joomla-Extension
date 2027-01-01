<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Service\DefinitionSnapshot;
use Joomla\Component\Regforms\Administrator\Service\WriteBackWarnings;
use Joomla\Component\Regforms\Site\Service\FailureNotice;
use Joomla\Component\Regforms\Site\Service\RecipientFields;

class EmailtemplateModel extends AdminModel
{
    protected $text_prefix = 'COM_REGFORMS_EMAILTEMPLATE';

    public function getTable($name = 'Emailtemplate', $prefix = 'Administrator', $options = [])
    {
        return parent::getTable($name, $prefix, $options);
    }

    public function getForm($data = [], $loadData = true): Form|bool
    {
        $form = $this->loadForm('com_regforms.emailtemplate', 'emailtemplate', ['control' => 'jform', 'load_data' => $loadData]);

        if (empty($form)) {
            return false;
        }

        return $form;
    }

    /** Saved: a recipient that families can change through a Write back question is warned about (#80). */
    public function save($data)
    {
        if (!parent::save($data)) {
            return false;
        }
        $db = $this->getDatabase();
        $tpl = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['form_definition_id', 'recipient_fields', 'failure_recipient_fields']))
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('id') . ' = ' . (int) $this->getState($this->getName() . '.id')))->loadObject();
        $tournamentId = $tpl ? DefinitionSnapshot::tournamentOfForm($db, (int) $tpl->form_definition_id) : 0;
        if ($tournamentId) {
            $warnings = (new WriteBackWarnings($db, $tournamentId))->recipients();
            $ids = array_merge(RecipientFields::fieldIds(RecipientFields::decode($tpl->recipient_fields)),
                RecipientFields::fieldIds(RecipientFields::decode($tpl->failure_recipient_fields)));
            foreach (array_unique($ids) as $fieldId) {
                if (isset($warnings[$fieldId])) {
                    Factory::getApplication()->enqueueMessage($warnings[$fieldId], 'warning');
                }
            }
        }

        return true;
    }

    protected function loadFormData(): mixed
    {
        $data = Factory::getApplication()->getUserState('com_regforms.edit.emailtemplate.data', []);

        if (empty($data)) {
            $data = $this->getItem();
        }

        // The Failures and bounces section starts from the default text (FailureNotice) while it has none
        foreach (['failure_subject' => Text::_(FailureNotice::DEFAULT_SUBJECT_KEY), 'failure_body' => Text::_(FailureNotice::DEFAULT_BODY_KEY)] as $key => $default) {
            if (is_object($data) && trim((string) ($data->$key ?? '')) === '') {
                $data->$key = $default;
            } elseif (is_array($data) && trim((string) ($data[$key] ?? '')) === '') {
                $data[$key] = $default;
            }
        }

        // For new items, pull form_definition_id from the URL
        if (is_object($data) && empty($data->form_definition_id)) {
            $data->form_definition_id = Factory::getApplication()->getInput()->getInt('form_definition_id', 0);
        } elseif (is_array($data) && empty($data['form_definition_id'])) {
            $data['form_definition_id'] = Factory::getApplication()->getInput()->getInt('form_definition_id', 0);
        }

        return $data;
    }

    /**
     * Get available placeholder fields for the associated form definition.
     *
     * Returns:
     *   own => field labels for this form
     *   ownTitle => this form's title (for #list)
     *   ownCode => this form's code
     *   parents => [ { id, title, code, fields: [...] }, ... ] walking up the full parent chain
     *   children => [ { title, relationshipType, fields: [labels] } ] for each child form
     */
    public function getAvailablePlaceholders(int $formDefinitionId): array
    {
        $db = $this->getDatabase();

        // Get this form definition
        $query = $db->getQuery(true)
            ->select('fd.parent_form_id, fd.title, fd.code')
            ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
            ->where($db->quoteName('fd.id') . ' = ' . (int) $formDefinitionId);
        $formDef = $db->setQuery($query)->loadObject();

        // Get fields from this form definition (code + label)
        $query = $db->getQuery(true)
            ->select('ff.name, ff.label, ff.field_type, ff.field_config')
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->where($db->quoteName('ff.form_definition_id') . ' = ' . (int) $formDefinitionId)
            ->order($db->quoteName('ff.sort_order') . ' ASC');
        $fields = $db->setQuery($query)->loadObjectList() ?: [];

        // Walk the full parent chain
        $parents = [];
        $currentParentId = $formDef ? $formDef->parent_form_id : null;
        while ($currentParentId) {
            $query = $db->getQuery(true)
                ->select('fd.id, fd.parent_form_id, fd.title, fd.code')
                ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
                ->where($db->quoteName('fd.id') . ' = ' . (int) $currentParentId);
            $parentDef = $db->setQuery($query)->loadObject();

            if (!$parentDef) {
                break;
            }

            $query = $db->getQuery(true)
                ->select('ff.name, ff.label, ff.field_type, ff.field_config')
                ->from($db->quoteName('#__regforms_form_fields', 'ff'))
                ->where($db->quoteName('ff.form_definition_id') . ' = ' . (int) $parentDef->id)
                ->order($db->quoteName('ff.sort_order') . ' ASC');
            $parentFields = $db->setQuery($query)->loadObjectList() ?: [];

            $parents[] = [
                'id' => (int) $parentDef->id,
                'title' => $parentDef->title,
                'code' => $parentDef->code,
                'fields' => $parentFields,
            ];

            $currentParentId = $parentDef->parent_form_id;
        }

        // Get child form definitions (sub_form and linked)
        $query = $db->getQuery(true)
            ->select('fd.id, fd.title, fd.code, fd.relationship_type')
            ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
            ->where($db->quoteName('fd.parent_form_id') . ' = ' . (int) $formDefinitionId)
            ->order($db->quoteName('fd.sort_order') . ' ASC');
        $childFormDefs = $db->setQuery($query)->loadObjectList() ?: [];

        $children = [];
        foreach ($childFormDefs as $childDef) {
            $query = $db->getQuery(true)
                ->select('ff.name, ff.label, ff.field_type, ff.field_config')
                ->from($db->quoteName('#__regforms_form_fields', 'ff'))
                ->where($db->quoteName('ff.form_definition_id') . ' = ' . (int) $childDef->id)
                ->order($db->quoteName('ff.sort_order') . ' ASC');
            $childFields = $db->setQuery($query)->loadObjectList() ?: [];

            $children[] = [
                'title' => $childDef->title,
                'code' => $childDef->code,
                'relationshipType' => $childDef->relationship_type,
                'fields' => $childFields,
            ];
        }

        return [
            'own' => $fields,
            'ownTitle' => $formDef ? $formDef->title : '',
            'ownCode' => $formDef ? $formDef->code : '',
            'parents' => $parents,
            'children' => $children,
        ];
    }

    /**
     * Get EMAIL-type fields accessible from this form's submission context.
     * Only includes fields from this form and its parent chain (not siblings or children),
     * since a recipient is read from the submission's own answers and its parent submissions'.
     */
    public function getEmailFields(int $formDefinitionId): array
    {
        $db = $this->getDatabase();

        // Collect accessible form definition IDs: this form + parent chain
        $accessibleFormIds = [(int) $formDefinitionId];

        $currentId = $formDefinitionId;
        while ($currentId) {
            $query = $db->getQuery(true)
                ->select('parent_form_id')
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('id') . ' = ' . (int) $currentId);
            $parentId = $db->setQuery($query)->loadResult();

            if ($parentId) {
                $accessibleFormIds[] = (int) $parentId;
                $currentId = (int) $parentId;
            } else {
                break;
            }
        }

        $idList = implode(',', $accessibleFormIds);

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('ff.id', 'field_id'),
                $db->quoteName('fd.title', 'form_title'),
                $db->quoteName('ff.name', 'field_code'),
                $db->quoteName('ff.label', 'field_label'),
            ])
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('ff.form_definition_id'))
            ->where($db->quoteName('fd.id') . ' IN (' . $idList . ')')
            ->where($db->quoteName('ff.field_type') . ' IN (' . $db->quote('EMAIL') . ')')
            ->order($db->quoteName('fd.sort_order') . ' ASC, ' . $db->quoteName('ff.sort_order') . ' ASC');

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Duplicate an email template. Returns the new template ID.
     */
    public function duplicate(int $templateId): int
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('id') . ' = ' . (int) $templateId);
        $original = $db->setQuery($query)->loadObject();

        if (!$original) {
            throw new \RuntimeException(Text::_('COM_REGFORMS_GONE_TEMPLATE'));
        }

        $table = $this->getTable();
        $table->id = 0;
        $table->form_definition_id = $original->form_definition_id;
        $table->event = $original->event;
        $table->subject = $original->subject . ' (Copy)';
        $table->body = $original->body;
        $table->recipient_fields = $original->recipient_fields;
        $table->fixed_to = $original->fixed_to;
        $table->fixed_bcc = $original->fixed_bcc;
        foreach (['failure_enabled', 'failure_subject', 'failure_body', 'failure_recipient_fields', 'failure_fixed_to', 'failure_fixed_bcc'] as $column) {
            $table->$column = $original->$column;
        }
        $table->enabled = 0; // Disabled by default
        $table->created = null;
        $table->modified = null;

        if (!$table->store()) {
            throw new \RuntimeException($table->getError());
        }

        return (int) $table->id;
    }
}
