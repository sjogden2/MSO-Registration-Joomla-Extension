<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Service\DefinitionSnapshot;
use Joomla\Component\Regforms\Administrator\Service\WriteBackWarnings;

class FormfieldModel extends AdminModel
{
    protected $text_prefix = 'COM_REGFORMS_FORMFIELD';

    public function getTable($name = 'Formfield', $prefix = 'Administrator', $options = [])
    {
        return parent::getTable($name, $prefix, $options);
    }

    public function getForm($data = [], $loadData = true): Form|bool
    {
        $form = $this->loadForm('com_regforms.formfield', 'formfield', ['control' => 'jform', 'load_data' => $loadData]);

        if (empty($form)) {
            return false;
        }

        return $form;
    }

    /** Saved: a Write back to an email that receives emails, or to the Team number field, is warned about (#80). */
    public function save($data)
    {
        if (!parent::save($data)) {
            return false;
        }
        $id = (int) $this->getState($this->getName() . '.id');
        $db = $this->getDatabase();
        [, $tournamentId] = DefinitionSnapshot::formOfField($db, $id);
        if ($tournamentId && ($warning = (new WriteBackWarnings($db, $tournamentId))->forQuestion($id)) !== '') {
            Factory::getApplication()->enqueueMessage($warning, 'warning');
        }

        return true;
    }

    protected function loadFormData(): mixed
    {
        $data = Factory::getApplication()->getUserState('com_regforms.edit.formfield.data', []);

        if (empty($data)) {
            $data = $this->getItem();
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
     * Get supported field types and their metadata.
     */
    public static function getFieldTypes(): array
    {
        return [
            'TEXT' => ['label' => 'Text', 'hasOptions' => false],
            'NUMBER' => ['label' => 'Number', 'hasOptions' => false],
            'EMAIL' => ['label' => 'Email', 'hasOptions' => false],
            'PHONE' => ['label' => 'Phone', 'hasOptions' => false],
            'PARAGRAPH_TEXT' => ['label' => 'Paragraph Text', 'hasOptions' => false],
            'MULTIPLE_CHOICE' => ['label' => 'Multiple Choice', 'hasOptions' => true],
            'CHECKBOX' => ['label' => 'Checkboxes', 'hasOptions' => true],
            'LIST' => ['label' => 'Dropdown', 'hasOptions' => true],
            'MULTI_COLUMN' => ['label' => 'Dropdown (Several Columns)', 'hasOptions' => false, 'hasTable' => true],
            'RANK' => ['label' => 'Rank (Sortable)', 'hasOptions' => true],
            'GRID' => ['label' => 'Grid (Radio)', 'hasOptions' => false, 'hasGrid' => true],
            'CHECKBOX_GRID' => ['label' => 'Grid (Checkbox)', 'hasOptions' => false, 'hasGrid' => true],
            'SCALE' => ['label' => 'Scale', 'hasOptions' => false, 'hasScale' => true],
            'RATING' => ['label' => 'Rating', 'hasOptions' => false, 'hasScale' => true],
            'DATE' => ['label' => 'Date', 'hasOptions' => false],
            'DATETIME' => ['label' => 'Date & Time', 'hasOptions' => false],
            'TIME' => ['label' => 'Time', 'hasOptions' => false],
            'DURATION' => ['label' => 'Duration', 'hasOptions' => false],
            'SECTION_HEADER' => ['label' => 'Section Header', 'hasOptions' => false, 'isDisplay' => true],
            'PAGE_BREAK' => ['label' => 'Page Break', 'hasOptions' => false, 'isDisplay' => true],
            'IMAGE' => ['label' => 'Image', 'hasOptions' => false, 'isMedia' => true],
            'VIDEO' => ['label' => 'Video', 'hasOptions' => false, 'isMedia' => true],
            'SCHEDULE' => ['label' => 'Schedule', 'hasOptions' => false, 'hasSchedule' => true],
        ];
    }
}
