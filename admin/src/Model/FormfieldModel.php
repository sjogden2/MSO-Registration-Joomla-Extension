<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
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
     * The question types in the Question Type list's groups and order (plan Phase 10, P27): group language key =>
     * types. Rating is gone (P23); a stored or imported RATING question is refused.
     */
    public const GROUPS = [
        'COM_REGFORMS_TYPE_GROUP_SHORT' => ['TEXT', 'PARAGRAPH_TEXT', 'EMAIL', 'PHONE', 'NUMBER'],
        'COM_REGFORMS_TYPE_GROUP_CHOOSE' => ['MULTIPLE_CHOICE', 'CHECKBOX', 'LIST', 'MULTI_COLUMN'],
        'COM_REGFORMS_TYPE_GROUP_TOURNAMENT' => ['SCHEDULE'],
        'COM_REGFORMS_TYPE_GROUP_DATETIME' => ['DATE', 'DATETIME', 'TIME', 'DURATION'],
        'COM_REGFORMS_TYPE_GROUP_SCALES' => ['SCALE', 'RANK', 'GRID', 'CHECKBOX_GRID'],
        'COM_REGFORMS_TYPE_GROUP_LAYOUT' => ['SECTION_HEADER', 'PAGE_BREAK', 'IMAGE', 'VIDEO'],
    ];

    /** Types with nothing to answer: Required does not apply (P22; SubmissionValidator::DISPLAY_ONLY_TYPES). */
    public const NO_ANSWER_TYPES = ['SECTION_HEADER', 'PAGE_BREAK', 'IMAGE', 'VIDEO'];

    /**
     * Supported question types and their metadata; the label is the type's name everywhere (COM_REGFORMS_TYPE_<TYPE>).
     */
    public static function getFieldTypes(): array
    {
        $types = [
            'TEXT' => ['hasOptions' => false],
            'NUMBER' => ['hasOptions' => false],
            'EMAIL' => ['hasOptions' => false],
            'PHONE' => ['hasOptions' => false],
            'PARAGRAPH_TEXT' => ['hasOptions' => false],
            'MULTIPLE_CHOICE' => ['hasOptions' => true],
            'CHECKBOX' => ['hasOptions' => true],
            'LIST' => ['hasOptions' => true],
            'MULTI_COLUMN' => ['hasOptions' => false, 'hasTable' => true],
            'RANK' => ['hasOptions' => true],
            'GRID' => ['hasOptions' => false, 'hasGrid' => true],
            'CHECKBOX_GRID' => ['hasOptions' => false, 'hasGrid' => true],
            'SCALE' => ['hasOptions' => false, 'hasScale' => true],
            'DATE' => ['hasOptions' => false],
            'DATETIME' => ['hasOptions' => false],
            'TIME' => ['hasOptions' => false],
            'DURATION' => ['hasOptions' => false],
            'SECTION_HEADER' => ['hasOptions' => false, 'isDisplay' => true],
            'PAGE_BREAK' => ['hasOptions' => false, 'isDisplay' => true],
            'IMAGE' => ['hasOptions' => false, 'isMedia' => true],
            'VIDEO' => ['hasOptions' => false, 'isMedia' => true],
            'SCHEDULE' => ['hasOptions' => false, 'hasSchedule' => true],
        ];
        foreach ($types as $type => &$meta) {
            $meta = ['label' => Text::_('COM_REGFORMS_TYPE_' . $type)] + $meta;
        }

        return $types;
    }
}
